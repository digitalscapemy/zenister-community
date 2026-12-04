import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import BatchPageController from '@/actions/App/Http/Controllers/Posts/BatchPageController';
import {
    addBatchRows,
    createBatch,
    deleteBatch,
    deleteBatchRows,
    errorMessage,
    getBatch,
    getBatchRows,
    isAbort,
    listBatches,
    scheduleBatch,
    updateBatch,
    updateBatchRows,
} from '@/features/batch/api';
import { BatchRequestError } from '@/features/batch/api';
import { getComposerData } from '@/features/posts/api';
import { plan } from '@/routes';
import type {
    Batch,
    BatchImportResult,
    BatchRow,
    BatchRowChanges,
    ComposerData,
    CreateBatchInput,
} from '@/types';

/** What the screen is waiting for, so the right button shows a spinner. */
export type BatchAction =
    | 'import'
    | 'defaults'
    | 'rows'
    | 'schedule'
    | 'delete'
    | null;

type Options = {
    workspace: string;
    /** The batch in the address; `null` on the "new batch" page. */
    batchId: string | null;
};

const POLL_MS = 1500;

const isUuid = (value: string) =>
    /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(
        value,
    );

/** Tell the person what went wrong, unless the request was only called off. */
function fail(error: unknown) {
    if (!isAbort(error)) {
        toast.error(errorMessage(error));
    }
}

/** A row as it will look once the server has taken the change, for the moment in between. */
function withChanges(row: BatchRow, changes: BatchRowChanges): BatchRow {
    const { media, ...fields } = changes;
    const next: BatchRow = { ...row, ...fields };

    if (changes.channel_ids) {
        next.unmatched_channels = [];
    }

    if (media) {
        next.media = media.map((value) => {
            const known = row.media.find((item) => item.value === value);

            return (
                known ?? {
                    value,
                    kind: isUuid(value) ? 'file' : 'link',
                    file: null,
                }
            );
        });
    }

    return next;
}

/**
 * Everything the Batch screen does with the server: open a batch (or start
 * one), keep its rows, change them, schedule, and follow the run.
 *
 * The rows live on the server; what is kept here is a copy for the grid.
 * A change shows at once and is confirmed by the answer, which brings the
 * row's fresh status and issues.
 */
export function useBatch({ workspace, batchId }: Options) {
    const [id, setId] = useState(batchId);
    const [data, setData] = useState<ComposerData | null>(null);
    const [batch, setBatch] = useState<Batch | null>(null);
    const [rows, setRows] = useState<BatchRow[]>([]);
    const [recent, setRecent] = useState<Batch[]>([]);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [acting, setActing] = useState<BatchAction>(null);
    const [lastImport, setLastImport] = useState<BatchImportResult | null>(
        null,
    );
    /** Why "Schedule" was refused (the plan's allowance, nothing ready). */
    const [scheduleError, setScheduleError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);

    /** The newest change sent for each row: an older answer must not overwrite it. */
    const sent = useRef(new Map<string, number>());
    const loadedFor = useRef<string | null>(null);

    // Open: the channels and the member's rights, and the batch with its rows.
    useEffect(() => {
        if (!workspace) {
            return;
        }

        const controller = new AbortController();

        Promise.all([
            getComposerData(workspace, controller.signal),
            id ? getBatch(workspace, id, controller.signal) : null,
            // A batch this screen has just created already has its rows.
            id && loadedFor.current !== id
                ? getBatchRows(workspace, id, 0, controller.signal)
                : null,
            id ? null : listBatches(workspace, controller.signal),
        ])
            .then(([composer, opened, loaded, list]) => {
                setData(composer);
                setLoadError(null);

                if (opened) {
                    setBatch(opened.batch);
                }

                if (loaded && id) {
                    loadedFor.current = id;
                    setRows(loaded);
                }

                if (list) {
                    setRecent(list.data);
                }
            })
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setLoadError(errorMessage(error));
                }
            });

        return () => controller.abort();
    }, [workspace, id, attempt]);

    const reloadRows = useCallback(
        async (batchKey: string) => {
            setRows(await getBatchRows(workspace, batchKey));
        },
        [workspace],
    );

    // While a run is going, ask how far it is. When it ends, read the rows again.
    const running = batch?.status === 'scheduling';

    useEffect(() => {
        if (!running || !id) {
            return;
        }

        let stopped = false;

        const timer = window.setInterval(() => {
            getBatch(workspace, id)
                .then(async ({ batch: next }) => {
                    if (stopped) {
                        return;
                    }

                    if (next.status !== 'scheduling') {
                        await reloadRows(id);

                        const left =
                            next.counts.invalid +
                            next.counts.failed +
                            next.counts.valid;

                        if (next.status === 'failed') {
                            toast.error(
                                next.error ??
                                    'Scheduling stopped. Press Schedule to carry on.',
                            );
                        } else if (left > 0) {
                            toast.message(
                                `${next.counts.scheduled.toLocaleString()} scheduled. ${left.toLocaleString()} ${left === 1 ? 'row needs' : 'rows need'} a look.`,
                            );
                        } else {
                            toast.success(
                                `All ${next.counts.scheduled.toLocaleString()} rows are scheduled.`,
                            );
                        }
                    }

                    setBatch(next);
                })
                .catch(() => {
                    // A missed beat is fine: the next one asks again.
                });
        }, POLL_MS);

        return () => {
            stopped = true;
            window.clearInterval(timer);
        };
    }, [running, id, workspace, reloadRows]);

    /** Start the batch: from CSV text, or with empty rows. */
    const start = async (input: CreateBatchInput): Promise<boolean> => {
        setActing('import');

        try {
            const result = await createBatch(workspace, input);
            const loaded = await getBatchRows(workspace, result.batch.id);

            loadedFor.current = result.batch.id;
            setBatch(result.batch);
            setRows(loaded);
            setLastImport(result.import);
            setId(result.batch.id);

            // The batch now has an address of its own.
            router.replace({
                url: BatchPageController.edit({
                    batch: result.batch.id,
                }).url,
                preserveState: true,
                preserveScroll: true,
            });

            return true;
        } catch (error) {
            fail(error);

            return false;
        } finally {
            setActing(null);
        }
    };

    /** Add rows to the open batch: CSV text, or empty rows. */
    const addRows = async (input: {
        csv?: string;
        blank?: number;
    }): Promise<boolean> => {
        if (!id) {
            return start(
                input.csv
                    ? { csv: input.csv, source: 'paste' }
                    : { blank: input.blank ?? 1, source: 'grid' },
            );
        }

        setActing('import');

        try {
            const result = await addBatchRows(workspace, id, input);
            const added = await getBatchRows(
                workspace,
                id,
                result.import.from_row_no - 1,
            );

            setBatch(result.batch);
            setRows((current) => [
                ...current.filter(
                    (row) => row.row_no < result.import.from_row_no,
                ),
                ...added,
            ]);

            if (input.csv) {
                setLastImport(result.import);
            }

            return true;
        } catch (error) {
            fail(error);

            return false;
        } finally {
            setActing(null);
        }
    };

    /** Change one row. Shows at once; the answer brings its new status and issues. */
    const editRow = useCallback(
        (rowId: string, changes: BatchRowChanges) => {
            if (!id) {
                return;
            }

            const stamp = (sent.current.get(rowId) ?? 0) + 1;
            sent.current.set(rowId, stamp);

            setRows((current) =>
                current.map((row) =>
                    row.id === rowId ? withChanges(row, changes) : row,
                ),
            );

            updateBatchRows(workspace, id, [rowId], changes)
                .then((result) => {
                    if (sent.current.get(rowId) !== stamp) {
                        return;
                    }

                    const fresh = result.rows?.[0];

                    setBatch(result.batch);

                    if (fresh) {
                        setRows((current) =>
                            current.map((row) =>
                                row.id === rowId ? fresh : row,
                            ),
                        );
                    }
                })
                .catch((error: unknown) => {
                    fail(error);
                    void reloadRows(id).catch(() => undefined);
                });
        },
        [id, workspace, reloadRows],
    );

    /** The same change on many rows, or on all of them. */
    const editRows = async (
        ids: string[] | 'all',
        changes: BatchRowChanges,
    ): Promise<boolean> => {
        if (!id || (ids !== 'all' && ids.length === 0)) {
            return false;
        }

        setActing('rows');

        try {
            const result = await updateBatchRows(workspace, id, ids, changes);

            setBatch(result.batch);

            if (result.rows) {
                const fresh = new Map(result.rows.map((row) => [row.id, row]));

                setRows((current) =>
                    current.map((row) => fresh.get(row.id) ?? row),
                );
            } else {
                await reloadRows(id);
            }

            return true;
        } catch (error) {
            fail(error);

            return false;
        } finally {
            setActing(null);
        }
    };

    const removeRows = async (ids: string[]): Promise<boolean> => {
        if (!id || ids.length === 0) {
            return false;
        }

        setActing('rows');

        try {
            const result = await deleteBatchRows(workspace, id, ids);

            setBatch(result.batch);
            await reloadRows(id);

            return true;
        } catch (error) {
            fail(error);

            return false;
        } finally {
            setActing(null);
        }
    };

    /** The batch's name, timezone, default channels or platform options. All but the name re-check every row. */
    const setDefaults = async (input: {
        name?: string | null;
        timezone?: string;
        channel_ids?: string[];
        channel_options?: Record<
            string,
            { post_type: string | null; options: Record<string, unknown> }
        >;
    }): Promise<boolean> => {
        if (!id) {
            return false;
        }

        setActing('defaults');

        try {
            const result = await updateBatch(workspace, id, input);

            setBatch(result.batch);

            if (
                input.timezone !== undefined ||
                input.channel_ids !== undefined ||
                input.channel_options !== undefined
            ) {
                await reloadRows(id);
            }

            return true;
        } catch (error) {
            fail(error);

            return false;
        } finally {
            setActing(null);
        }
    };

    /** Schedule every row that is ready. Also carries on a run that stopped. */
    const schedule = async (): Promise<boolean> => {
        if (!id) {
            return false;
        }

        setActing('schedule');
        setScheduleError(null);

        try {
            const result = await scheduleBatch(workspace, id);

            setBatch(result.batch);
            await reloadRows(id);

            // Where jobs run inside the request, the run is already over.
            if (result.batch.status !== 'scheduling') {
                toast.success(
                    `${result.batch.counts.scheduled.toLocaleString()} scheduled.`,
                );
            }

            return true;
        } catch (error) {
            if (
                error instanceof BatchRequestError &&
                (error.code === 'plan_limit_reached' ||
                    error.code === 'invalid_state')
            ) {
                setScheduleError(error.message);
                // The rows were checked again on the way: show what changed.
                void Promise.all([getBatch(workspace, id), reloadRows(id)])
                    .then(([fresh]) => setBatch(fresh.batch))
                    .catch(() => undefined);
            } else {
                fail(error);
            }

            return false;
        } finally {
            setActing(null);
        }
    };

    const remove = async () => {
        if (!id) {
            return;
        }

        setActing('delete');

        try {
            await deleteBatch(workspace, id);
            toast.success(
                'Batch deleted. Posts it already scheduled stay on Plan.',
            );
            router.visit(plan().url);
        } catch (error) {
            fail(error);
            setActing(null);
        }
    };

    return {
        data,
        batch,
        rows,
        recent,
        loadError,
        retryLoad: () => setAttempt((count) => count + 1),
        acting,
        lastImport,
        dismissImport: () => setLastImport(null),
        scheduleError,
        clearScheduleError: () => setScheduleError(null),
        start,
        addRows,
        editRow,
        editRows,
        removeRows,
        setDefaults,
        schedule,
        remove,
    };
}

export type BatchController = ReturnType<typeof useBatch>;
