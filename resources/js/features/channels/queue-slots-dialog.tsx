import { CircleAlert, Globe, Plus, X } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useId, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { fieldClass } from '@/components/zen/form';
import { errorMessage, isAbort } from '@/features/posts/api';
import {
    describeWall,
    isClock,
    timezoneLabel,
    todayKey,
} from '@/features/posts/time';
import { getChannelQueue, saveChannelQueue } from '@/features/posts/timing-api';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { Channel, ChannelQueue, QueueSlot } from '@/types';

export const WEEKDAYS = [
    { value: 1, short: 'Mon', long: 'Monday' },
    { value: 2, short: 'Tue', long: 'Tuesday' },
    { value: 3, short: 'Wed', long: 'Wednesday' },
    { value: 4, short: 'Thu', long: 'Thursday' },
    { value: 5, short: 'Fri', long: 'Friday' },
    { value: 6, short: 'Sat', long: 'Saturday' },
    { value: 7, short: 'Sun', long: 'Sunday' },
] as const;

const keyOf = (slot: QueueSlot) => `${slot.weekday} ${slot.time}`;

function sorted(slots: QueueSlot[]): QueueSlot[] {
    return [...slots].sort(
        (a, b) => a.weekday - b.weekday || a.time.localeCompare(b.time),
    );
}

type Props = {
    /** The channel whose queue is edited; `null` closes the dialog. */
    channel: Channel | null;
    workspace: string;
    onClose: () => void;
    /** After a save, with what the server now has. */
    onSaved: (queue: ChannelQueue) => void;
};

/** A channel's weekly queue slots: the times "Add to queue" fills, one post per slot. */
export function QueueSlotsDialog({
    channel,
    workspace,
    onClose,
    onSaved,
}: Props) {
    return (
        <Dialog
            open={channel !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent className="sm:max-w-xl">
                {channel && (
                    <QueueSlotsBody
                        key={channel.id}
                        channel={channel}
                        workspace={workspace}
                        onClose={onClose}
                        onSaved={onSaved}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function QueueSlotsBody({
    channel,
    workspace,
    onClose,
    onSaved,
}: Props & { channel: Channel }) {
    const id = useId();
    const [queue, setQueue] = useState<ChannelQueue | null>(null);
    const [slots, setSlots] = useState<QueueSlot[]>([]);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [time, setTime] = useState('09:00');
    const [days, setDays] = useState<number[]>([1, 2, 3, 4, 5]);

    useEffect(() => {
        const controller = new AbortController();

        getChannelQueue(workspace, channel.id, controller.signal)
            .then((loaded) => {
                setQueue(loaded);
                setSlots(loaded.slots);
            })
            .catch((problem: unknown) => {
                if (!isAbort(problem)) {
                    setLoadError(errorMessage(problem));
                }
            });

        return () => controller.abort();
    }, [workspace, channel.id]);

    const canEdit = queue?.can.update ?? false;
    const changed =
        queue !== null &&
        sorted(slots).map(keyOf).join('|') !==
            sorted(queue.slots).map(keyOf).join('|');
    const addable =
        isClock(time) &&
        days.some(
            (weekday) =>
                !slots.some(
                    (slot) => slot.weekday === weekday && slot.time === time,
                ),
        );

    const add = () => {
        if (!isClock(time)) {
            return;
        }

        const taken = new Set(slots.map(keyOf));

        setSlots(
            sorted([
                ...slots,
                ...days
                    .map((weekday) => ({ weekday, time }))
                    .filter((slot) => !taken.has(keyOf(slot))),
            ]),
        );
        setError(null);
    };

    const save = async () => {
        setSaving(true);
        setError(null);

        try {
            const saved = await saveChannelQueue(workspace, channel.id, slots);

            onSaved(saved);
            toast.success(
                saved.slots.length === 0
                    ? `${channel.name} has no queue slots now.`
                    : `Queue slots saved for ${channel.name}.`,
            );
            onClose();
        } catch (problem) {
            setError(errorMessage(problem));
        } finally {
            setSaving(false);
        }
    };

    const next = queue?.next[0];

    return (
        <div className="grid gap-5" data-test="queue-slots">
            <DialogHeader>
                <DialogTitle>Queue slots</DialogTitle>
                <DialogDescription>
                    The times{' '}
                    <strong className="text-foreground">{channel.name}</strong>{' '}
                    posts from its queue each week. &quot;Add to queue&quot;
                    gives a post the next free one.
                </DialogDescription>
            </DialogHeader>

            {loadError ? (
                <p
                    role="alert"
                    className="flex items-start gap-2 rounded-2xl border border-bad/40 bg-bad/10 px-4 py-3 text-[15px] font-medium text-pretty text-bad"
                >
                    <CircleAlert className="mt-0.5 size-4.5 shrink-0" />
                    {loadError}
                </p>
            ) : queue === null ? (
                <div className="grid justify-items-center gap-2 py-8 text-muted-foreground">
                    <Spinner className="size-6" />
                    <span className="text-sm">Loading the queue</span>
                </div>
            ) : (
                <>
                    {canEdit && (
                        <div className="grid gap-3 rounded-2xl border border-white/10 bg-panel-2 p-3.5">
                            <div className="flex flex-wrap items-end gap-2.5">
                                <div className="grid gap-1.5">
                                    <Label
                                        htmlFor={`${id}-time`}
                                        className="text-sm"
                                    >
                                        Time
                                    </Label>
                                    <input
                                        id={`${id}-time`}
                                        type="time"
                                        data-test="queue-slot-time"
                                        value={time}
                                        step={300}
                                        onChange={(event) =>
                                            setTime(event.target.value)
                                        }
                                        className={cn(
                                            fieldClass,
                                            'w-36 border bg-panel font-mono text-[15px] [color-scheme:dark] outline-none md:text-[15px]',
                                        )}
                                    />
                                </div>
                                <Button
                                    type="button"
                                    data-test="queue-slot-add"
                                    disabled={!addable}
                                    onClick={add}
                                    className="h-12"
                                >
                                    <Plus />
                                    Add
                                </Button>
                            </div>
                            <div
                                role="group"
                                aria-label="Days this time is added to"
                                className="flex flex-wrap gap-1.5"
                            >
                                {WEEKDAYS.map((day) => {
                                    const on = days.includes(day.value);

                                    return (
                                        <button
                                            key={day.value}
                                            type="button"
                                            aria-pressed={on}
                                            aria-label={day.long}
                                            onClick={() =>
                                                setDays(
                                                    on
                                                        ? days.filter(
                                                              (value) =>
                                                                  value !==
                                                                  day.value,
                                                          )
                                                        : [...days, day.value],
                                                )
                                            }
                                            className={cn(
                                                'h-10 min-w-12 rounded-full border px-3 text-sm font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                                on
                                                    ? 'border-transparent bg-foreground text-background'
                                                    : 'border-white/10 bg-panel text-muted-foreground hover:text-foreground',
                                            )}
                                        >
                                            {day.short}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    <ul className="grid gap-1.5" aria-label="Slots by day">
                        {WEEKDAYS.map((day) => {
                            const own = slots.filter(
                                (slot) => slot.weekday === day.value,
                            );

                            return (
                                <li
                                    key={day.value}
                                    className="grid grid-cols-[3rem_minmax(0,1fr)] items-start gap-3 rounded-2xl px-1 py-1.5"
                                >
                                    <span className="pt-1.5 text-sm font-semibold text-muted-foreground">
                                        {day.short}
                                    </span>
                                    <div className="flex min-h-9 flex-wrap items-center gap-1.5">
                                        <AnimatePresence
                                            initial={false}
                                            mode="popLayout"
                                        >
                                            {own.map((slot) => (
                                                <motion.span
                                                    key={keyOf(slot)}
                                                    layout
                                                    initial={{
                                                        opacity: 0,
                                                        scale: 0.8,
                                                    }}
                                                    animate={{
                                                        opacity: 1,
                                                        scale: 1,
                                                        transition: spring,
                                                    }}
                                                    exit={{
                                                        opacity: 0,
                                                        scale: 0.8,
                                                        transition: ease,
                                                    }}
                                                    data-test="queue-slot"
                                                    className="inline-flex h-9 items-center gap-1 rounded-full border border-channels/40 bg-channels/10 pr-1 pl-3 font-mono text-sm font-medium"
                                                >
                                                    {slot.time}
                                                    {canEdit ? (
                                                        <button
                                                            type="button"
                                                            aria-label={`Remove ${day.long} ${slot.time}`}
                                                            onClick={() =>
                                                                setSlots(
                                                                    slots.filter(
                                                                        (
                                                                            other,
                                                                        ) =>
                                                                            keyOf(
                                                                                other,
                                                                            ) !==
                                                                            keyOf(
                                                                                slot,
                                                                            ),
                                                                    ),
                                                                )
                                                            }
                                                            className="grid size-7 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/10 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                                                        >
                                                            <X className="size-3.5" />
                                                        </button>
                                                    ) : (
                                                        <span className="w-2" />
                                                    )}
                                                </motion.span>
                                            ))}
                                        </AnimatePresence>
                                        {own.length === 0 && (
                                            <span
                                                aria-hidden
                                                className="h-9 w-20 rounded-full border border-dashed border-white/15"
                                            />
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>

                    <div className="grid gap-1.5 text-[13px] text-muted-foreground">
                        <p className="flex items-center gap-1.5 font-mono text-xs">
                            <Globe className="size-3.5 shrink-0" />
                            Workspace time: {timezoneLabel(queue.timezone)}
                        </p>
                        <p className="text-pretty">
                            {queue.waiting === 0
                                ? 'No posts are waiting in this queue.'
                                : `${queue.waiting} ${queue.waiting === 1 ? 'post is' : 'posts are'} waiting in this queue. They keep the time they have.`}
                            {next && !changed && (
                                <>
                                    {' '}
                                    Next free slot:{' '}
                                    <span className="font-mono text-foreground">
                                        {describeWall(
                                            next.local_time.slice(0, 16),
                                            todayKey(queue.timezone),
                                        )}
                                    </span>
                                    .
                                </>
                            )}
                        </p>
                        {!canEdit && (
                            <p className="text-pretty">
                                Your role can see queue slots. An editor or
                                admin can change them.
                            </p>
                        )}
                    </div>
                </>
            )}

            {error && (
                <p
                    role="alert"
                    className="flex items-start gap-2 rounded-2xl border border-bad/40 bg-bad/10 px-4 py-3 text-[15px] font-medium text-pretty text-bad"
                >
                    <CircleAlert className="mt-0.5 size-4.5 shrink-0" />
                    {error}
                </p>
            )}

            <DialogFooter>
                {canEdit && slots.length > 0 && (
                    <Button
                        type="button"
                        variant="ghost"
                        className="text-muted-foreground sm:mr-auto"
                        disabled={saving}
                        onClick={() => setSlots([])}
                    >
                        Clear all
                    </Button>
                )}
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        {canEdit ? 'Cancel' : 'Close'}
                    </Button>
                </DialogClose>
                {canEdit && (
                    <Button
                        type="button"
                        data-test="queue-slots-save"
                        disabled={!changed || saving}
                        onClick={() => void save()}
                    >
                        {saving && <Spinner />}
                        Save slots
                    </Button>
                )}
            </DialogFooter>
        </div>
    );
}
