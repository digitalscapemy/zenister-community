import { router } from '@inertiajs/react';
import { CirclePause, CirclePlay, Pencil, Repeat } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useId, useState } from 'react';
import { toast } from 'sonner';
import SeriesController from '@/actions/App/Http/Controllers/Posts/SeriesController';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { FieldError, fieldClass } from '@/components/zen/form';
import {
    RepeatControl,
    repeatFromSeries,
    repeatOff,
    repeatProblem,
    toRepeatInput,
} from '@/features/composer/repeat-control';
import type { RepeatValue } from '@/features/composer/repeat-control';
import { errorMessage, request } from '@/features/posts/api';
import {
    describeWall,
    isClock,
    todayKey,
    wallTime,
} from '@/features/posts/time';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { plan } from '@/routes';
import type {
    Post,
    PostOccurrenceSeries,
    RepeatPostResponse,
    SeriesResponse,
} from '@/types';

/** A repeating post as the server sends it since repeat can take queue slots. */
type Series = PostOccurrenceSeries & {
    /** Each occurrence takes the next free queue slot on or after its day. */
    uses_queue?: boolean;
};

const pill = (active: boolean) =>
    cn(
        'h-10 rounded-full border px-3.5 text-sm font-medium transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-50',
        active
            ? 'border-transparent bg-foreground text-background'
            : 'border-white/10 bg-panel text-foreground hover:bg-accent',
    );

/**
 * A post that is one occurrence of a repeating post: what the rule is, and
 * everything that can be done about it from here. Change the rule, the
 * time or how it ends; pause and resume; use this post's content for all
 * upcoming ones; stop.
 *
 * Changing or pausing rewrites the upcoming posts nobody edited by hand,
 * and the post that is open may be one of them, so both go back to Plan.
 */
export function SeriesPanel({
    post,
    workspace: _workspace,
    timezone,
    busy,
    onStop,
    onApply,
}: {
    post: Post;
    workspace: string;
    timezone: string;
    busy: boolean;
    onStop: () => void;
    onApply: () => void;
}) {
    const id = useId();
    const series = post.series as Series | null;
    const [editing, setEditing] = useState(false);
    const [rule, setRule] = useState<RepeatValue>(repeatOff);
    const [timing, setTiming] = useState<'time' | 'queue'>('time');
    const [time, setTime] = useState('09:00');
    const [saving, setSaving] = useState<'rule' | 'status' | null>(null);
    const [error, setError] = useState<string | null>(null);

    if (!series) {
        return null;
    }

    const stopped = series.status === 'ended';
    const paused = series.status === 'paused';
    const working = busy || saving !== null;
    const next =
        series.next_run_at && !stopped && !paused
            ? describeWall(
                  wallTime(series.next_run_at, timezone),
                  todayKey(timezone),
              )
            : null;
    const problem =
        repeatProblem(rule, series.starts_on) ??
        (timing === 'time' && !isClock(time)
            ? 'Set the time the posts go out at.'
            : null);

    const open = () => {
        setRule(repeatFromSeries(series));
        setTiming(series.uses_queue ? 'queue' : 'time');
        setTime(series.uses_queue ? '09:00' : series.time);
        setError(null);
        setEditing(true);
    };

    /** Send a change, say what happened, and go back to Plan: the open post may have been rewritten. */
    const send = async (
        kind: 'rule' | 'status',
        input: Record<string, unknown>,
        done: string,
    ) => {
        setSaving(kind);
        setError(null);

        try {
            await request<SeriesResponse>(
                SeriesController.update({
                    series: series.id,
                }),
                input,
            );

            toast.success(done);
            router.visit(plan().url);
        } catch (failure) {
            setError(errorMessage(failure));
            setSaving(null);
        }
    };

    const save = () => {
        const input = toRepeatInput(rule);

        if (input === null || problem !== null) {
            return;
        }

        void send(
            'rule',
            {
                ...input,
                // Sent also when empty, so "the weekday it started on" can be chosen again.
                weekdays: input.weekdays ?? [],
                uses_queue: timing === 'queue',
                ...(timing === 'time' ? { time } : {}),
            },
            'Repeat changed. Upcoming posts were written again by the new rule.',
        );
    };

    return (
        <section
            aria-label="Repeat"
            data-test="composer-series"
            data-status={series.status}
            className="grid grid-cols-[minmax(0,1fr)] gap-3 rounded-2xl border border-white/10 bg-panel-2 px-4 py-3.5"
        >
            <div className="flex items-start gap-3">
                <span
                    className={cn(
                        'grid size-10 shrink-0 place-items-center rounded-full bg-white/10',
                        paused ? 'text-warn' : 'text-plan',
                    )}
                >
                    {paused ? (
                        <CirclePause className="size-4.5" />
                    ) : (
                        <Repeat className="size-4.5" />
                    )}
                </span>
                <div className="min-w-0">
                    <p className="text-base font-semibold">
                        {stopped
                            ? 'Repeat stopped'
                            : paused
                              ? `Paused · ${series.summary}`
                              : series.summary}
                    </p>
                    <p className="text-[13px] text-pretty text-muted-foreground">
                        {stopped
                            ? 'This post was part of a repeating post that has been stopped.'
                            : paused
                              ? 'This repeating post is paused: no new posts are written until you resume it.'
                              : 'This is one post of a repeating post. What you change here changes this post only.'}
                        {next && ` Next one by the rule: ${next}.`}
                        {series.ends.type === 'after_count' &&
                            series.ends.count !== null &&
                            ` Ends after ${series.ends.count} ${series.ends.count === 1 ? 'post' : 'posts'}.`}
                        {series.ends.type === 'on_date' &&
                            series.ends.at &&
                            ` Ends on ${series.ends.at}.`}
                    </p>
                </div>
            </div>

            {(series.can.update || series.can.stop) && !editing && (
                <div className="flex flex-wrap gap-2">
                    {series.can.update && (
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            data-test="series-edit"
                            disabled={working}
                            onClick={open}
                        >
                            <Pencil />
                            Change repeat
                        </Button>
                    )}
                    {series.can.update && (
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            data-test={
                                paused ? 'series-resume' : 'series-pause'
                            }
                            disabled={working}
                            onClick={() =>
                                void send(
                                    'status',
                                    { status: paused ? 'active' : 'paused' },
                                    paused
                                        ? 'Resumed. Upcoming posts were written again.'
                                        : 'Paused. Upcoming posts were removed and come back when you resume.',
                                )
                            }
                        >
                            {saving === 'status' ? (
                                <Spinner />
                            ) : paused ? (
                                <CirclePlay />
                            ) : (
                                <CirclePause />
                            )}
                            {paused ? 'Resume' : 'Pause'}
                        </Button>
                    )}
                    {series.can.update && post.can.update && (
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            data-test="series-apply"
                            disabled={working}
                            onClick={onApply}
                        >
                            Use this for all upcoming posts
                        </Button>
                    )}
                    {series.can.stop && (
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            data-test="series-stop"
                            disabled={working}
                            onClick={onStop}
                            className="text-muted-foreground hover:text-bad"
                        >
                            Stop repeating
                        </Button>
                    )}
                </div>
            )}

            <AnimatePresence initial={false}>
                {editing && (
                    <motion.div
                        initial={{ opacity: 0, height: 0 }}
                        animate={{
                            opacity: 1,
                            height: 'auto',
                            transition: ease,
                        }}
                        exit={{
                            opacity: 0,
                            height: 0,
                            transition: { duration: 0.12 },
                        }}
                        className="overflow-hidden"
                    >
                        <div
                            data-test="series-editor"
                            className="grid grid-cols-[minmax(0,1fr)] gap-3.5 p-0.5"
                        >
                            <RepeatControl
                                value={rule}
                                onChange={setRule}
                                date={series.starts_on}
                                time={timing === 'time' ? time : ''}
                                queue={timing === 'queue'}
                                disabled={working}
                                editing
                            />

                            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <span
                                    id={`${id}-timing`}
                                    className="text-sm font-semibold"
                                >
                                    Goes out
                                </span>
                                <div
                                    role="radiogroup"
                                    aria-labelledby={`${id}-timing`}
                                    className="flex flex-wrap gap-1.5"
                                >
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={timing === 'time'}
                                        data-test="series-timing-time"
                                        disabled={working}
                                        onClick={() => setTiming('time')}
                                        className={pill(timing === 'time')}
                                    >
                                        At a time
                                    </button>
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={timing === 'queue'}
                                        data-test="series-timing-queue"
                                        disabled={working}
                                        onClick={() => setTiming('queue')}
                                        className={pill(timing === 'queue')}
                                    >
                                        Next free slot
                                    </button>
                                </div>
                                {timing === 'time' && (
                                    <>
                                        <Label
                                            htmlFor={`${id}-time`}
                                            className="sr-only"
                                        >
                                            Time
                                        </Label>
                                        <input
                                            id={`${id}-time`}
                                            type="time"
                                            data-test="series-time"
                                            value={time}
                                            disabled={working}
                                            onChange={(event) =>
                                                setTime(event.target.value)
                                            }
                                            className={cn(
                                                fieldClass,
                                                'h-10 w-32 border px-3 font-mono text-[15px] [color-scheme:dark] outline-none md:text-[15px]',
                                            )}
                                        />
                                        <span className="text-[13px] text-muted-foreground">
                                            {series.timezone}
                                        </span>
                                    </>
                                )}
                            </div>

                            <FieldError
                                message={
                                    error ??
                                    (repeatProblem(rule, series.starts_on) ===
                                    null
                                        ? (problem ?? undefined)
                                        : undefined)
                                }
                            />

                            <p className="text-[13px] text-pretty text-muted-foreground">
                                Changes count from now on. Upcoming posts nobody
                                edited by hand are written again by the new
                                rule; posts that went out, or that you changed
                                yourself, stay as they are.
                            </p>

                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    data-test="series-save"
                                    disabled={working || problem !== null}
                                    onClick={save}
                                >
                                    {saving === 'rule' && <Spinner />}
                                    Save repeat
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="secondary"
                                    disabled={working}
                                    onClick={() => setEditing(false)}
                                >
                                    Cancel
                                </Button>
                            </div>
                        </div>
                    </motion.div>
                )}
            </AnimatePresence>

            {!editing && error && (
                <p role="alert" className="text-sm font-medium text-bad">
                    {error}
                </p>
            )}
        </section>
    );
}

/**
 * "Repeat" under "Next free slot": the post takes a queue slot now, and
 * again on each day the rule names, always the first slot that is free on
 * or after that day. Starting it is its own button, here, because the
 * button at the bottom of the composer adds the post to the queue once.
 */
export function QueueRepeat({
    post,
    workspace: _workspace,
    timezone,
    ready,
    blocked,
    disabled,
}: {
    /** The saved post; null while nothing has been saved yet. */
    post: Post | null;
    workspace: string;
    timezone: string;
    /** Saved, checked and every channel has a slot: it can be queued. */
    ready: boolean;
    /** Why it cannot be queued yet, in words. */
    blocked: string | null;
    disabled: boolean;
}) {
    const [value, setValue] = useState<RepeatValue>(repeatOff);
    const [starting, setStarting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const today = todayKey(timezone);
    const input = toRepeatInput(value);
    const problem = repeatProblem(value, today);

    const start = async () => {
        if (post === null || input === null) {
            return;
        }

        setStarting(true);
        setError(null);

        try {
            const { series } = await request<RepeatPostResponse>(
                SeriesController.store({
                    post: post.id,
                }),
                { at: `${today}T00:00`, queue: true, repeat: input },
            );

            toast.success(`Added to the queue. ${series.summary}.`);
            router.visit(plan().url);
        } catch (failure) {
            setError(errorMessage(failure));
            setStarting(false);
        }
    };

    return (
        <div className="grid grid-cols-[minmax(0,1fr)] gap-3">
            <RepeatControl
                value={value}
                onChange={setValue}
                date={today}
                time=""
                queue
                disabled={disabled || starting}
            />

            {input !== null && (
                <div className="grid gap-2">
                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                        <Button
                            type="button"
                            data-test="when-queue-repeat"
                            disabled={
                                disabled ||
                                starting ||
                                !ready ||
                                problem !== null
                            }
                            onClick={() => void start()}
                        >
                            {starting ? <Spinner /> : <Repeat />}
                            Add to queue and repeat
                        </Button>
                        {!ready && blocked && (
                            <span className="min-w-0 flex-1 basis-40 text-sm text-pretty text-muted-foreground">
                                {blocked}
                            </span>
                        )}
                    </div>
                    {error && (
                        <p
                            role="alert"
                            className="text-sm font-medium text-pretty text-bad"
                        >
                            {error}
                        </p>
                    )}
                    <p className="text-[13px] text-pretty text-muted-foreground">
                        This button starts the repeat. “Add to queue” at the
                        bottom adds this post once, without repeating.
                    </p>
                </div>
            )}
        </div>
    );
}
