import { workspaceHeaders } from '@/lib/workspace';
import {
    ArrowLeft,
    ChevronDown,
    FlaskConical,
    RefreshCw,
    RotateCcw,
    Send,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import FlowController from '@/actions/App/Http/Controllers/Flows/FlowController';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Panel } from '@/components/zen/panel';
import { timeAgo } from '@/features/channels/status';
import { RUN_LABELS, toneDot, toneText } from '@/features/flows/summary';
import type { Tone } from '@/features/flows/summary';
import type {
    CatalogAction,
    Flow,
    FlowRun,
    FlowRunStep,
    FlowRunsResponse,
} from '@/features/flows/types';
import { ConfirmDialog } from '@/features/webhooks/confirm-dialog';
import { ease, fadeUp, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { edit as editPost } from '@/routes/posts';

type Props = {
    workspace: string;
    flow: Flow;
    actions: CatalogAction[];
    /** Whether the member may test the flow and retry its runs. */
    canManage: boolean;
    /** Opened with "Test run": start a test that sends nothing right away. */
    startWithTest?: boolean;
    onClose: () => void;
};

const TEST_FROM: Record<NonNullable<FlowRun['test']>['from'], string> = {
    recent: 'Run with what set this flow off the last time.',
    latest: 'Run with the newest real thing its trigger is about.',
    sample: 'Run with made-up sample data: this flow has not been set off yet.',
};

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** POST as JSON and read the run that comes back, or throw the sentence the server gave. */
async function postForRun(url: string, body: unknown = {}): Promise<FlowRun> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
            ...workspaceHeaders(),
        },
        body: JSON.stringify(body),
    });

    const data = (await response.json().catch(() => null)) as {
        run?: FlowRun;
        message?: string;
        errors?: Record<string, string[]>;
    } | null;

    if (!response.ok || !data?.run) {
        const first = data?.errors && Object.values(data.errors)[0]?.[0];

        throw new Error(
            first ??
                (response.status === 403
                    ? 'Your role cannot do this in this workspace.'
                    : response.status === 419
                      ? 'Your session has expired. Reload the page and try again.'
                      : response.status === 429
                        ? 'That was a lot at once. Wait a moment and try again.'
                        : 'Something went wrong on our side. Try again.'),
        );
    }

    return data.run;
}

const STEP_LABELS: Record<
    FlowRunStep['status'],
    { label: string; tone: Tone }
> = {
    pending: { label: 'Not reached', tone: 'muted' },
    waiting: { label: 'Waiting', tone: 'warn' },
    running: { label: 'Running', tone: 'warn' },
    succeeded: { label: 'Done', tone: 'ok' },
    failed: { label: 'Failed', tone: 'bad' },
};

function clock(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

/** Every run of one flow, newest first, with how each action went. */
export function RunHistory({
    workspace,
    flow,
    actions,
    canManage,
    startWithTest = false,
    onClose,
}: Props) {
    const [runs, setRuns] = useState<FlowRunsResponse | null>(null);
    const [failed, setFailed] = useState(false);
    const [loading, setLoading] = useState(true);
    const [open, setOpen] = useState<string | null>(null);
    const [now, setNow] = useState(() => Date.now());
    /** What is being sent: a test, a real run, or the retry of one run. */
    const [acting, setActing] = useState<string | null>(null);
    const [actionError, setActionError] = useState<string | null>(null);
    const [confirmingReal, setConfirmingReal] = useState(false);
    const [retrying, setRetrying] = useState<FlowRun | null>(null);
    const autoTested = useRef(false);

    const load = useCallback(
        async (signal?: AbortSignal) => {
            setLoading(true);
            setFailed(false);

            try {
                const response = await fetch(
                    FlowController.runs({
                        flow: flow.id,
                    }).url,
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        signal,
                    },
                );

                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                setRuns((await response.json()) as FlowRunsResponse);
                setNow(Date.now());
            } catch (error) {
                if (
                    !(
                        error instanceof DOMException &&
                        error.name === 'AbortError'
                    )
                ) {
                    setFailed(true);
                }
            } finally {
                if (!signal?.aborted) {
                    setLoading(false);
                }
            }
        },
        [workspace, flow.id],
    );

    useEffect(() => {
        const controller = new AbortController();

        void load(controller.signal);

        return () => controller.abort();
    }, [load]);

    /** Put a run that just came back at the top (or in its place) and open it. */
    const show = (run: FlowRun) => {
        setRuns((current) => {
            if (current === null) {
                return { data: [run], shown: 1, total: 0 };
            }

            const known = current.data.some((item) => item.id === run.id);

            return {
                ...current,
                data: known
                    ? current.data.map((item) =>
                          item.id === run.id ? run : item,
                      )
                    : [run, ...current.data],
                shown: known ? current.shown : current.shown + 1,
            };
        });
        setOpen(run.id);
        setNow(Date.now());
    };

    const test = async (real: boolean) => {
        setActing(real ? 'real' : 'test');
        setActionError(null);

        try {
            const run = await postForRun(
                FlowController.test({ flow: flow.id })
                    .url,
                real ? { real: true, confirm: true } : {},
            );

            show(run);

            // A real run is carried out by a worker: look again in a moment.
            if (run.status === 'running') {
                window.setTimeout(() => void load(), 2500);
            }
        } catch (error) {
            setActionError(
                error instanceof Error ? error.message : 'Try again.',
            );
        } finally {
            setActing(null);
            setConfirmingReal(false);
        }
    };

    const retry = async (run: FlowRun) => {
        setActing(run.id);
        setActionError(null);

        try {
            const next = await postForRun(
                FlowController.retry({
                    flow: flow.id,
                    run: run.id,
                }).url,
            );

            show(next);

            if (next.status === 'running') {
                window.setTimeout(() => void load(), 2500);
            }
        } catch (error) {
            setActionError(
                error instanceof Error ? error.message : 'Try again.',
            );
        } finally {
            setActing(null);
            setRetrying(null);
        }
    };

    // Opened through "Test run": one test that sends nothing, once.
    useEffect(() => {
        if (startWithTest && canManage && !autoTested.current) {
            autoTested.current = true;
            void test(false);
        }
        // Only when the view opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return (
        <motion.div
            variants={stagger}
            initial="hidden"
            animate="show"
            data-test="flow-runs"
            className="flex flex-col gap-6"
        >
            <motion.div
                variants={fadeUp}
                className="flex flex-wrap items-center justify-between gap-3"
            >
                <button
                    type="button"
                    onClick={onClose}
                    className="inline-flex items-center gap-2 rounded-full text-[15px] font-semibold text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    <ArrowLeft className="size-4" /> All flows
                </button>
                <div className="flex flex-wrap items-center gap-2">
                    {canManage && (
                        <>
                            <Button
                                data-test="flow-test-dry"
                                disabled={acting !== null}
                                onClick={() => void test(false)}
                                className="bg-(--c) text-[#111] hover:bg-(--c)/90"
                            >
                                {acting === 'test' ? (
                                    <Spinner />
                                ) : (
                                    <FlaskConical />
                                )}
                                Test run
                            </Button>
                            <Button
                                variant="outline"
                                data-test="flow-test-real"
                                disabled={acting !== null}
                                onClick={() => setConfirmingReal(true)}
                            >
                                <Send /> Run for real
                            </Button>
                        </>
                    )}
                    <Button
                        variant="secondary"
                        disabled={loading}
                        onClick={() => void load()}
                    >
                        <RefreshCw className={cn(loading && 'animate-spin')} />
                        Refresh
                    </Button>
                </div>
            </motion.div>

            <motion.div variants={fadeUp}>
                <h2 className="font-display text-3xl leading-tight font-extrabold tracking-[-0.025em]">
                    Runs of <span className="text-(--c)">{flow.name}</span>
                </h2>
                <p className="mt-1 text-[15px] text-muted-foreground">
                    Every time this flow was set off, with what each action did.
                    Kept for 90 days.
                    {canManage &&
                        ' A test run shows what each action would do and sends nothing.'}
                </p>
            </motion.div>

            <AnimatePresence>
                {actionError && (
                    <motion.p
                        role="alert"
                        data-test="flow-run-error"
                        initial={{ opacity: 0, y: -6 }}
                        animate={{ opacity: 1, y: 0 }}
                        exit={{ opacity: 0 }}
                        transition={ease}
                        className="rounded-2xl border border-bad/30 bg-bad/10 px-4 py-3 text-[15px] font-medium text-pretty text-bad"
                    >
                        {actionError}
                    </motion.p>
                )}
            </AnimatePresence>

            {runs === null && loading && (
                <Panel className="flex items-center gap-3 p-6 text-[15px] text-muted-foreground">
                    <Spinner /> Loading runs…
                </Panel>
            )}

            {failed && (
                <Panel className="flex flex-wrap items-center gap-3 border-bad/40 p-6">
                    <p
                        role="alert"
                        className="text-[15px] font-medium text-bad"
                    >
                        The runs could not be loaded.
                    </p>
                    <Button variant="secondary" onClick={() => void load()}>
                        Try again
                    </Button>
                </Panel>
            )}

            {runs !== null && runs.data.length === 0 && (
                <Panel className="grid gap-2 p-7">
                    <h3 className="font-display text-2xl font-extrabold tracking-[-0.02em]">
                        No runs yet
                    </h3>
                    <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                        {flow.status === 'active'
                            ? 'This flow is on. Its first run shows up here the next time it is set off.'
                            : 'This flow is off, so nothing sets it off. Switch it on from the list.'}
                    </p>
                </Panel>
            )}

            {runs !== null && runs.data.length > 0 && (
                <ul className="grid gap-2.5">
                    {runs.data.map((run) => (
                        <RunRow
                            key={run.id}
                            run={run}
                            now={now}
                            open={open === run.id}
                            workspace={workspace}
                            actions={actions}
                            canRetry={canManage}
                            retrying={acting === run.id}
                            onRetry={() => setRetrying(run)}
                            onToggle={() =>
                                setOpen(open === run.id ? null : run.id)
                            }
                        />
                    ))}
                </ul>
            )}

            {runs !== null && runs.total > runs.shown && (
                <p className="text-sm text-muted-foreground">
                    Showing the latest {runs.shown} of {runs.total} runs.
                </p>
            )}

            <ConfirmDialog
                open={confirmingReal}
                title="Run this flow for real?"
                confirm="Run for real"
                cancel="Do not run"
                busy={acting !== null}
                onConfirm={() => void test(true)}
                onClose={() => setConfirmingReal(false)}
            >
                <span className="font-semibold text-foreground">
                    {flow.name}
                </span>{' '}
                runs once now, with what set it off the last time, and really
                does what its actions say: it can write and publish a post,
                reply to a person or call your webhook again. The run is marked
                as a test. To only see what would happen, use Test run instead.
            </ConfirmDialog>

            <ConfirmDialog
                open={retrying !== null}
                title="Retry this run?"
                confirm="Retry"
                cancel="Leave it"
                busy={acting !== null}
                onConfirm={() => retrying && void retry(retrying)}
                onClose={() => setRetrying(null)}
            >
                The action that failed is tried again, and the ones after it
                follow. Actions that already worked are not repeated. It runs
                with the actions as they were when the flow was set off.
            </ConfirmDialog>
        </motion.div>
    );
}

function RunRow({
    run,
    now,
    open,
    workspace,
    actions,
    canRetry,
    retrying,
    onRetry,
    onToggle,
}: {
    run: FlowRun;
    now: number;
    open: boolean;
    workspace: string;
    actions: CatalogAction[];
    canRetry: boolean;
    retrying: boolean;
    onRetry: () => void;
    onToggle: () => void;
}) {
    const state = RUN_LABELS[run.status];
    const when = run.created_at ?? run.started_at;
    const dry = run.test?.dry === true;

    return (
        <li data-test="flow-run" data-status={run.status}>
            <Panel className="overflow-hidden rounded-[20px]">
                <button
                    type="button"
                    aria-expanded={open}
                    onClick={onToggle}
                    className="flex w-full flex-wrap items-center gap-x-4 gap-y-2 px-5 py-4 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-inset"
                >
                    <span
                        className={cn(
                            'inline-flex h-8 shrink-0 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-3 text-sm font-semibold',
                            toneText[state.tone],
                        )}
                    >
                        <span
                            aria-hidden
                            className={cn(
                                'size-2 rounded-full',
                                toneDot[state.tone],
                            )}
                        />
                        {run.waiting || run.held ? 'Waiting' : state.label}
                    </span>
                    {run.test && (
                        <span
                            data-test="flow-run-test"
                            className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full border border-(--c)/40 bg-(--c)/12 px-3 text-sm font-semibold text-(--c)"
                        >
                            <FlaskConical className="size-3.5" />
                            {dry ? 'Test · nothing sent' : 'Test · real'}
                        </span>
                    )}
                    <span className="min-w-0 flex-1 basis-64 truncate text-[16px] font-medium">
                        {run.trigger.summary || 'Run'}
                    </span>
                    <span className="text-sm text-muted-foreground">
                        {when ? timeAgo(when, now) : ''}
                    </span>
                    <ChevronDown
                        aria-hidden
                        className={cn(
                            'size-4 shrink-0 text-muted-foreground transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </button>

                <AnimatePresence initial={false}>
                    {open && (
                        <motion.div
                            initial={{ height: 0, opacity: 0 }}
                            animate={{ height: 'auto', opacity: 1 }}
                            exit={{ height: 0, opacity: 0 }}
                            transition={ease}
                            className="overflow-hidden"
                        >
                            <div className="grid gap-3 border-t border-white/10 px-5 py-4">
                                {when && (
                                    <p className="text-sm text-muted-foreground">
                                        Set off {clock(when)}
                                        {run.finished_at &&
                                            ` · finished ${clock(run.finished_at)}`}
                                        {run.waiting &&
                                            run.resume_at &&
                                            ` · carries on ${clock(run.resume_at)}`}
                                        {run.retries > 0 &&
                                            ` · retried ${run.retries === 1 ? 'once' : `${run.retries} times`}`}
                                    </p>
                                )}

                                {run.held && (
                                    <p
                                        data-test="flow-run-held"
                                        className="rounded-2xl border border-warn/30 bg-warn/10 px-4 py-3 text-[15px] font-medium text-pretty text-warn"
                                    >
                                        This flow ran as often as it may in an
                                        hour, so this run waits for a free place
                                        {run.resume_at &&
                                            ` and starts around ${clock(run.resume_at)}`}
                                        . Nothing is lost.
                                    </p>
                                )}

                                {run.test && (
                                    <p className="rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-[15px] text-pretty text-muted-foreground">
                                        {dry
                                            ? 'A test: this is what each action would do. Nothing was sent, posted or saved.'
                                            : 'A test that ran for real: its actions were carried out.'}{' '}
                                        {TEST_FROM[run.test.from]}
                                        {run.test.unmet_condition && dry && (
                                            <span className="mt-1 block font-medium text-warn">
                                                A real run would be skipped
                                                here: {run.test.unmet_condition}
                                            </span>
                                        )}
                                    </p>
                                )}

                                {run.status === 'skipped' && run.error && (
                                    <p className="rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-[15px] text-muted-foreground">
                                        {run.error}
                                    </p>
                                )}

                                {run.status !== 'skipped' && (
                                    <ol className="grid gap-2">
                                        {run.steps.map((step) => (
                                            <StepRow
                                                key={step.index}
                                                step={step}
                                                workspace={workspace}
                                                label={
                                                    actions.find(
                                                        (item) =>
                                                            item.type ===
                                                            step.type,
                                                    )?.label ??
                                                    step.type ??
                                                    'Action'
                                                }
                                            />
                                        ))}
                                    </ol>
                                )}

                                {run.status === 'failed' && canRetry && (
                                    <div className="flex flex-wrap items-center gap-3">
                                        <Button
                                            variant="secondary"
                                            data-test="flow-run-retry"
                                            disabled={retrying}
                                            onClick={onRetry}
                                        >
                                            {retrying ? (
                                                <Spinner />
                                            ) : (
                                                <RotateCcw />
                                            )}
                                            Retry
                                        </Button>
                                        <span className="text-sm text-muted-foreground">
                                            Tries the failed action again; what
                                            already worked is not repeated.
                                        </span>
                                    </div>
                                )}
                            </div>
                        </motion.div>
                    )}
                </AnimatePresence>
            </Panel>
        </li>
    );
}

function StepRow({
    step,
    label,
    workspace,
}: {
    step: FlowRunStep;
    label: string;
    workspace: string;
}) {
    const state = STEP_LABELS[step.status];
    const postId =
        typeof step.output.post_id === 'string' ? step.output.post_id : null;
    const notes = outputNotes(step);
    const dry = step.output.dry_run === true;
    const would =
        typeof step.output.would === 'string' ? step.output.would : null;
    const text = typeof step.output.text === 'string' ? step.output.text : null;

    return (
        <li
            data-test="flow-run-step"
            data-status={step.status}
            className="grid gap-1.5 rounded-2xl border border-white/10 bg-panel-2/60 px-4 py-3"
        >
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span className="grid size-7 shrink-0 place-items-center rounded-full bg-white/10 text-sm font-bold">
                    {step.index + 1}
                </span>
                <span className="text-[16px] font-semibold">{label}</span>
                <span
                    className={cn(
                        'ml-auto text-sm font-semibold',
                        toneText[state.tone],
                    )}
                >
                    {dry && step.status === 'succeeded'
                        ? 'Would run'
                        : state.label}
                </span>
            </div>

            {dry && would && (
                <p data-test="flow-run-would" className="text-[15px]">
                    {would}
                </p>
            )}

            {dry && text && (
                <p className="rounded-xl border border-white/10 bg-panel px-3.5 py-2.5 text-[15px] break-words whitespace-pre-wrap">
                    {text}
                </p>
            )}

            {step.status === 'waiting' && step.wait_until && (
                <p className="text-sm text-muted-foreground">
                    Carries on {clock(step.wait_until)}.
                    {step.error && ` Last try: ${step.error.message}`}
                </p>
            )}

            {step.status === 'failed' && step.error && (
                <p role="alert" className="text-[15px] font-medium text-bad">
                    {step.error.message}
                </p>
            )}

            {notes.map((note) => (
                <p key={note} className="text-sm text-muted-foreground">
                    {note}
                </p>
            ))}

            {postId && (
                <a
                    href={
                        editPost({ post: postId }).url
                    }
                    className="justify-self-start text-sm font-semibold text-(--c) underline-offset-4 outline-none hover:underline focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    Open the post
                </a>
            )}
        </li>
    );
}

/** What an action left behind, in words. */
function outputNotes(step: FlowRunStep): string[] {
    const output = step.output;
    const notes: string[] = [];

    if (typeof output.notified === 'number') {
        notes.push(
            `Notified ${output.notified} ${output.notified === 1 ? 'person' : 'people'}.`,
        );
    }

    if (typeof output.response_status === 'number') {
        notes.push(`The address answered ${output.response_status}.`);
    }

    if (typeof output.scheduled_at === 'string') {
        notes.push(`Scheduled for ${clock(output.scheduled_at)}.`);
    }

    if (output.already_removed === true) {
        notes.push('The post had already been removed.');
    }

    if (typeof output.image === 'string') {
        notes.push(output.image);
    }

    return notes;
}
