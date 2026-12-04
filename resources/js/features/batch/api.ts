import { workspaceHeaders } from '@/lib/workspace';
import BatchController from '@/actions/App/Http/Controllers/Posts/BatchController';
import type {
    BatchErrorResponse,
    BatchImportResponse,
    BatchListResponse,
    BatchResponse,
    BatchRow,
    BatchRowChanges,
    BatchRowsResponse,
    BatchRowsUpdatedResponse,
    CreateBatchInput,
} from '@/types';

/** A request the server refused: a sentence for the person, plus what the server said. */
export class BatchRequestError extends Error {
    constructor(
        message: string,
        readonly status: number,
        readonly body: BatchErrorResponse | null = null,
    ) {
        super(message);
        this.name = 'BatchRequestError';
    }

    get code(): BatchErrorResponse['code'] | null {
        return this.body?.code ?? null;
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function messageFor(status: number, body: BatchErrorResponse | null): string {
    const first = body?.errors && Object.values(body.errors)[0]?.[0];

    if (first) {
        return first;
    }

    if (status === 403) {
        return 'Your role cannot do this in this workspace.';
    }

    if (status === 404) {
        return 'This batch no longer exists.';
    }

    if (status === 419) {
        return 'Your session has expired. Reload the page and try again.';
    }

    if (status === 429) {
        return 'That was a lot at once. Wait a moment and try again.';
    }

    if (status < 500 && (body?.detail || body?.message)) {
        return body.detail ?? body.message ?? '';
    }

    return 'Something went wrong on our side. Try again.';
}

async function request<T>(
    route: { url: string; method: string },
    body?: unknown,
    signal?: AbortSignal,
): Promise<T> {
    let response: Response;

    try {
        response = await fetch(route.url, {
            method: route.method.toUpperCase(),
            credentials: 'same-origin',
            signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
                ...workspaceHeaders(),
                ...(body === undefined
                    ? {}
                    : { 'Content-Type': 'application/json' }),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') {
            throw error;
        }

        throw new BatchRequestError(
            'The connection was lost. Check your internet and try again.',
            0,
        );
    }

    const data: unknown =
        response.status === 204
            ? null
            : await response.json().catch(() => null);

    if (!response.ok) {
        const error =
            data && typeof data === 'object'
                ? (data as BatchErrorResponse)
                : null;

        throw new BatchRequestError(
            messageFor(response.status, error),
            response.status,
            error,
        );
    }

    return data as T;
}

export function listBatches(
    workspace: string,
    signal?: AbortSignal,
): Promise<BatchListResponse> {
    return request(BatchController.index(), undefined, signal);
}

export function createBatch(
    workspace: string,
    input: CreateBatchInput,
): Promise<BatchImportResponse> {
    return request(BatchController.store(), input);
}

export function getBatch(
    workspace: string,
    batch: string,
    signal?: AbortSignal,
): Promise<BatchResponse> {
    return request(
        BatchController.show({ batch }),
        undefined,
        signal,
    );
}

export function updateBatch(
    workspace: string,
    batch: string,
    input: {
        name?: string | null;
        timezone?: string;
        channel_ids?: string[];
        /** Platform options every row uses, by channel ID. The whole set. */
        channel_options?: Record<
            string,
            { post_type: string | null; options: Record<string, unknown> }
        >;
    },
): Promise<BatchResponse> {
    return request(
        BatchController.update({ batch }),
        input,
    );
}

export function deleteBatch(workspace: string, batch: string): Promise<null> {
    return request(BatchController.destroy({ batch }));
}

/** Every row from `after` on, read page by page. */
export async function getBatchRows(
    workspace: string,
    batch: string,
    after = 0,
    signal?: AbortSignal,
): Promise<BatchRow[]> {
    const rows: BatchRow[] = [];
    let cursor: number | null = after;

    while (cursor !== null) {
        const page: BatchRowsResponse = await request(
            BatchController.rows(
                { batch },
                { query: { after: String(cursor), limit: '500' } },
            ),
            undefined,
            signal,
        );

        rows.push(...page.data);
        cursor = page.next_after;
    }

    return rows;
}

export function addBatchRows(
    workspace: string,
    batch: string,
    input: { csv?: string; blank?: number },
): Promise<BatchImportResponse> {
    return request(
        BatchController.addRows({ batch }),
        input,
    );
}

/** `ids` = these rows; `'all'` = every row that is still open. */
export function updateBatchRows(
    workspace: string,
    batch: string,
    ids: string[] | 'all',
    changes: BatchRowChanges,
): Promise<BatchRowsUpdatedResponse> {
    return request(
        BatchController.updateRows({ batch }),
        ids === 'all' ? { all: true, changes } : { ids, changes },
    );
}

export function deleteBatchRows(
    workspace: string,
    batch: string,
    ids: string[],
): Promise<BatchResponse & { deleted: number }> {
    return request(
        BatchController.deleteRows({ batch }),
        { ids },
    );
}

export function scheduleBatch(
    workspace: string,
    batch: string,
): Promise<BatchResponse> {
    return request(
        BatchController.schedule({ batch }),
        {},
    );
}

/** True for the error fetch throws when its signal is aborted. */
export function isAbort(error: unknown): boolean {
    return error instanceof DOMException && error.name === 'AbortError';
}

export function errorMessage(error: unknown): string {
    return error instanceof Error
        ? error.message
        : 'Something went wrong. Try again.';
}
