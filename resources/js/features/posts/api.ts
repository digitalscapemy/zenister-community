import { workspaceHeaders } from '@/lib/workspace';
import ChannelController from '@/actions/App/Http/Controllers/Channels/ChannelController';
import PostController from '@/actions/App/Http/Controllers/Posts/PostController';
import type {
    ChannelResourceItem,
    ChannelResourcesResponse,
    ComposerData,
    PostCalendarResponse,
    PostErrorResponse,
    PostListQuery,
    PostListResponse,
    PostResponse,
    PostSavedResponse,
    SavePostInput,
    SchedulePostInput,
} from '@/types';

/** A request the server refused: a sentence for the person, plus what the server said. */
export class PostRequestError extends Error {
    constructor(
        message: string,
        readonly status: number,
        /** The whole error body: `code`, `validation`, `revision`, ... */
        readonly body: PostErrorResponse | null = null,
    ) {
        super(message);
        this.name = 'PostRequestError';
    }

    get code(): PostErrorResponse['code'] | null {
        return this.body?.code ?? null;
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function messageFor(status: number, body: PostErrorResponse | null): string {
    const first = body?.errors && Object.values(body.errors)[0]?.[0];

    if (first) {
        return first;
    }

    if (status === 403) {
        return 'Your role cannot do this in this workspace.';
    }

    if (status === 404) {
        return 'This post no longer exists.';
    }

    if (status === 419) {
        return 'Your session has expired. Reload the page and try again.';
    }

    if (status === 429) {
        return 'That was a lot at once. Wait a moment and try again.';
    }

    if (status < 500 && body?.message) {
        return body.message;
    }

    return 'Something went wrong on our side. Try again.';
}

export async function request<T>(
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

        throw new PostRequestError(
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
                ? (data as PostErrorResponse)
                : null;

        throw new PostRequestError(
            messageFor(response.status, error),
            response.status,
            error,
        );
    }

    return data as T;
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

function clean(query: Record<string, unknown>): Record<string, string> {
    const result: Record<string, string> = {};

    for (const [key, value] of Object.entries(query)) {
        if (Array.isArray(value)) {
            if (value.length > 0) {
                result[key] = value.join(',');
            }
        } else if (
            typeof value === 'string' ||
            typeof value === 'number' ||
            typeof value === 'boolean'
        ) {
            if (value !== '') {
                result[key] = String(value);
            }
        }
    }

    return result;
}

export function getComposerData(
    workspace: string,
    signal?: AbortSignal,
): Promise<ComposerData> {
    return request(PostController.composer(), undefined, signal);
}

/** The choices of a `resource` option of a channel (boards, categories). */
export async function listChannelResources(
    workspace: string,
    channel: string,
    kind: string,
    params: Record<string, string> = {},
    signal?: AbortSignal,
): Promise<ChannelResourceItem[]> {
    const response = await request<ChannelResourcesResponse>(
        ChannelController.resources(
            { channel, kind },
            { query: params },
        ),
        undefined,
        signal,
    );

    return response.data;
}

export function listPosts(
    workspace: string,
    query: PostListQuery = {},
    signal?: AbortSignal,
): Promise<PostListResponse> {
    return request(
        PostController.index({ query: clean(query) }),
        undefined,
        signal,
    );
}

export function getCalendar(
    workspace: string,
    query: { from: string; to: string } & Pick<
        PostListQuery,
        'status' | 'channel' | 'q'
    >,
    signal?: AbortSignal,
): Promise<PostCalendarResponse> {
    return request(
        PostController.calendar({ query: clean(query) }),
        undefined,
        signal,
    );
}

export function getPost(
    workspace: string,
    id: string,
    signal?: AbortSignal,
): Promise<PostSavedResponse> {
    return request(
        PostController.show({ post: id }),
        undefined,
        signal,
    );
}

export function createPost(
    workspace: string,
    input: SavePostInput,
): Promise<PostSavedResponse> {
    return request(PostController.store(), input);
}

export function updatePost(
    workspace: string,
    id: string,
    input: SavePostInput,
): Promise<PostSavedResponse> {
    return request(
        PostController.update({ post: id }),
        input,
    );
}

export function schedulePost(
    workspace: string,
    id: string,
    input: SchedulePostInput,
): Promise<PostResponse> {
    return request(
        PostController.schedule({ post: id }),
        input,
    );
}

export function reschedulePost(
    workspace: string,
    id: string,
    input: SchedulePostInput,
): Promise<PostResponse> {
    return request(
        PostController.reschedule({ post: id }),
        input,
    );
}

export function publishPostNow(
    workspace: string,
    id: string,
): Promise<PostResponse> {
    return request(
        PostController.publish({ post: id }),
        {},
    );
}

export function unschedulePost(
    workspace: string,
    id: string,
): Promise<PostResponse> {
    return request(
        PostController.unschedule({ post: id }),
        {},
    );
}

export function duplicatePost(
    workspace: string,
    id: string,
): Promise<PostResponse> {
    return request(
        PostController.duplicate({ post: id }),
        {},
    );
}

export function deletePost(workspace: string, id: string): Promise<null> {
    return request(
        PostController.destroy({ post: id }),
    );
}

export function retryTarget(
    workspace: string,
    id: string,
    target: string,
): Promise<PostResponse> {
    return request(
        PostController.retry({ post: id, target }),
        {},
    );
}

/** "Try again" on a first comment, repost or delete later that failed on one channel. */
export function retryAfterPublish(
    workspace: string,
    id: string,
    target: string,
    run: string,
): Promise<PostResponse> {
    return request(
        PostController.retryAfterPublish({
            post: id,
            target,
            run,
        }),
        {},
    );
}
