import { Repeat } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useId } from 'react';
import { Label } from '@/components/ui/label';
import { FieldError, fieldClass } from '@/components/zen/form';
import { WEEKDAYS } from '@/features/channels/queue-slots-dialog';
import { addDays, fullDay, isDayKey } from '@/features/posts/time';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { PostSeriesData, RepeatInput, SeriesFrequency } from '@/types';

export type RepeatValue = {
    frequency: 'off' | SeriesFrequency;
    /** Every N days, weeks or months. Absent = 1. */
    interval?: number;
    /** Weekly: 1 (Monday) to 7 (Sunday). Empty = the weekday of the picked date. */
    weekdays: number[];
    ends: 'never' | 'after_count' | 'on_date';
    count: number;
    /** `YYYY-MM-DD` */
    until: string;
};

export const repeatOff: RepeatValue = {
    frequency: 'off',
    weekdays: [],
    ends: 'never',
    count: 10,
    until: '',
};

const FREQUENCIES: { value: RepeatValue['frequency']; label: string }[] = [
    { value: 'off', label: 'Off' },
    { value: 'daily', label: 'Daily' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'monthly', label: 'Monthly' },
];

/** The most a rule can skip: "every 12 weeks". */
export const MAX_INTERVAL = 12;

const UNITS: Record<SeriesFrequency, [string, string]> = {
    daily: ['day', 'days'],
    weekly: ['week', 'weeks'],
    monthly: ['month', 'months'],
};

const intervalOf = (value: RepeatValue) => value.interval ?? 1;

/** The rule of an existing repeating post, as the control edits it. */
export function repeatFromSeries(series: PostSeriesData): RepeatValue {
    return {
        frequency: series.frequency,
        interval: series.interval,
        weekdays: series.weekdays,
        ends: series.ends.type,
        count: series.ends.count ?? 10,
        until: series.ends.at ?? '',
    };
}

const ENDS: { value: RepeatValue['ends']; label: string }[] = [
    { value: 'never', label: 'Never' },
    { value: 'after_count', label: 'After' },
    { value: 'on_date', label: 'On a date' },
];

/** 1 (Monday) to 7 (Sunday). */
function weekdayOf(day: string): number {
    const [year, month, date] = day.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, date)).getUTCDay() || 7;
}

/** The day the first post goes out: the picked day, or the first chosen weekday after it. */
export function firstDay(value: RepeatValue, date: string): string {
    if (
        value.frequency !== 'weekly' ||
        value.weekdays.length === 0 ||
        !isDayKey(date)
    ) {
        return date;
    }

    for (let offset = 0; offset < 7; offset++) {
        const day = addDays(date, offset);

        if (value.weekdays.includes(weekdayOf(day))) {
            return day;
        }
    }

    return date;
}

/** What is wrong with the repeat settings, in words; null when they can be used. */
export function repeatProblem(value: RepeatValue, date: string): string | null {
    if (value.frequency === 'off') {
        return null;
    }

    const interval = intervalOf(value);

    if (
        !Number.isInteger(interval) ||
        interval < 1 ||
        interval > MAX_INTERVAL
    ) {
        return `Enter how often, from 1 to ${MAX_INTERVAL}.`;
    }

    if (
        value.ends === 'after_count' &&
        (!Number.isInteger(value.count) || value.count < 1 || value.count > 500)
    ) {
        return 'Enter how many posts, from 1 to 500.';
    }

    if (value.ends === 'on_date') {
        if (!isDayKey(value.until)) {
            return 'Pick the last day it repeats on.';
        }

        if (isDayKey(date) && value.until < firstDay(value, date)) {
            return 'The last day is before the first post. Pick a later one.';
        }
    }

    return null;
}

/** What to send as `repeat`; null when repeat is off. */
export function toRepeatInput(value: RepeatValue): RepeatInput | null {
    if (value.frequency === 'off') {
        return null;
    }

    return {
        frequency: value.frequency,
        interval: intervalOf(value),
        ...(value.frequency === 'weekly' && value.weekdays.length > 0
            ? { weekdays: [...value.weekdays].sort((a, b) => a - b) }
            : {}),
        ends:
            value.ends === 'after_count'
                ? { type: 'after_count', count: value.count }
                : value.ends === 'on_date'
                  ? { type: 'on_date', at: value.until }
                  : { type: 'never' },
    };
}

/** "Repeats every 2 weeks on Mon, Thu at 09:00" */
function summary(
    value: RepeatValue,
    date: string,
    time: string,
    queue: boolean,
): string {
    const at = queue ? ', in the next free slot' : time ? ` at ${time}` : '';
    const interval = Number.isInteger(intervalOf(value))
        ? intervalOf(value)
        : 1;
    const every = (frequency: SeriesFrequency) =>
        interval > 1
            ? `every ${interval} ${UNITS[frequency][1]}`
            : `every ${UNITS[frequency][0]}`;

    if (value.frequency === 'daily') {
        return `Repeats ${every('daily')}${at}`;
    }

    if (value.frequency === 'monthly') {
        const day = isDayKey(date) ? Number(date.slice(8)) : null;

        return day === null
            ? `Repeats ${every('monthly')}${at}`
            : `Repeats ${every('monthly')} on day ${day}${at}${day > 28 ? ', or the last day of a shorter month' : ''}`;
    }

    const days =
        value.weekdays.length > 0
            ? value.weekdays
            : isDayKey(date)
              ? [weekdayOf(date)]
              : [];

    return `Repeats ${every('weekly')}${
        days.length > 0
            ? ` on ${WEEKDAYS.filter((day) => days.includes(day.value))
                  .map((day) => day.short)
                  .join(', ')}`
            : ''
    }${at}`;
}

const pill = (active: boolean) =>
    cn(
        'h-10 rounded-full border px-3.5 text-sm font-medium transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-50',
        active
            ? 'border-transparent bg-foreground text-background'
            : 'border-white/10 bg-panel-2 text-foreground hover:bg-accent',
    );

type Props = {
    value: RepeatValue;
    onChange: (value: RepeatValue) => void;
    /** The picked date (`YYYY-MM-DD`) and time (`HH:mm`). */
    date: string;
    time: string;
    disabled?: boolean;
    /** Each post takes the next free queue slot on or after its day, so there is no time to name. */
    queue?: boolean;
    /** Changing a repeating post that exists: there is no "Off" (stopping is its own button). */
    editing?: boolean;
};

/**
 * "Repeat" under the date and time: off by default, one tap for daily,
 * weekly or monthly. Everything else only shows once it is on.
 */
export function RepeatControl({
    value,
    onChange,
    date,
    time,
    disabled = false,
    queue = false,
    editing = false,
}: Props) {
    const id = useId();
    const unit =
        value.frequency === 'off'
            ? null
            : UNITS[value.frequency][intervalOf(value) === 1 ? 0 : 1];
    const on = value.frequency !== 'off';
    const problem = repeatProblem(value, date);
    const first = firstDay(value, date);
    const weekdays =
        value.weekdays.length > 0
            ? value.weekdays
            : isDayKey(date)
              ? [weekdayOf(date)]
              : [];

    return (
        <div
            className="grid gap-3 border-t border-white/10 pt-3.5"
            data-test="repeat-control"
        >
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <span
                    id={`${id}-label`}
                    className="inline-flex items-center gap-1.5 text-sm font-semibold"
                >
                    <Repeat className="size-4 text-muted-foreground" />
                    Repeat
                </span>
                <div
                    role="radiogroup"
                    aria-labelledby={`${id}-label`}
                    className="flex flex-wrap gap-1.5"
                >
                    {FREQUENCIES.filter(
                        (option) => !editing || option.value !== 'off',
                    ).map((option) => (
                        <button
                            key={option.value}
                            type="button"
                            role="radio"
                            aria-checked={value.frequency === option.value}
                            data-test={`repeat-${option.value}`}
                            disabled={disabled}
                            onClick={() =>
                                onChange({ ...value, frequency: option.value })
                            }
                            className={pill(value.frequency === option.value)}
                        >
                            {option.label}
                        </button>
                    ))}
                </div>
            </div>

            <AnimatePresence initial={false}>
                {on && (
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
                        <div className="grid gap-3.5 pb-0.5">
                            <div className="flex flex-wrap items-center gap-x-2 gap-y-2 text-sm">
                                <Label
                                    htmlFor={`${id}-interval`}
                                    className="text-sm font-semibold"
                                >
                                    Every
                                </Label>
                                <input
                                    id={`${id}-interval`}
                                    type="number"
                                    inputMode="numeric"
                                    min={1}
                                    max={MAX_INTERVAL}
                                    data-test="repeat-interval"
                                    value={
                                        Number.isNaN(intervalOf(value))
                                            ? ''
                                            : intervalOf(value)
                                    }
                                    disabled={disabled}
                                    onChange={(event) =>
                                        onChange({
                                            ...value,
                                            interval:
                                                event.target.valueAsNumber,
                                        })
                                    }
                                    className={cn(
                                        fieldClass,
                                        'h-10 w-20 border px-3 font-mono text-[15px] outline-none md:text-[15px]',
                                    )}
                                />
                                <span>{unit}</span>
                            </div>

                            {value.frequency === 'weekly' && (
                                <div
                                    role="group"
                                    aria-label="Days of the week"
                                    className="flex flex-wrap gap-1.5"
                                >
                                    {WEEKDAYS.map((day) => {
                                        const active = weekdays.includes(
                                            day.value,
                                        );

                                        return (
                                            <button
                                                key={day.value}
                                                type="button"
                                                aria-pressed={active}
                                                aria-label={day.long}
                                                disabled={
                                                    disabled ||
                                                    // At least one day stays on.
                                                    (active &&
                                                        weekdays.length === 1)
                                                }
                                                onClick={() =>
                                                    onChange({
                                                        ...value,
                                                        weekdays: active
                                                            ? weekdays.filter(
                                                                  (other) =>
                                                                      other !==
                                                                      day.value,
                                                              )
                                                            : [
                                                                  ...weekdays,
                                                                  day.value,
                                                              ],
                                                    })
                                                }
                                                className={cn(
                                                    pill(active),
                                                    'min-w-12 px-3 disabled:opacity-100',
                                                )}
                                            >
                                                {day.short}
                                            </button>
                                        );
                                    })}
                                </div>
                            )}

                            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <span
                                    id={`${id}-ends`}
                                    className="text-sm font-semibold"
                                >
                                    Ends
                                </span>
                                <div
                                    role="radiogroup"
                                    aria-labelledby={`${id}-ends`}
                                    className="flex flex-wrap gap-1.5"
                                >
                                    {ENDS.map((option) => (
                                        <button
                                            key={option.value}
                                            type="button"
                                            role="radio"
                                            aria-checked={
                                                value.ends === option.value
                                            }
                                            data-test={`repeat-ends-${option.value}`}
                                            disabled={disabled}
                                            onClick={() =>
                                                onChange({
                                                    ...value,
                                                    ends: option.value,
                                                })
                                            }
                                            className={pill(
                                                value.ends === option.value,
                                            )}
                                        >
                                            {option.label}
                                        </button>
                                    ))}
                                </div>
                                {value.ends === 'after_count' && (
                                    <span className="inline-flex items-center gap-2 text-sm">
                                        <Label
                                            htmlFor={`${id}-count`}
                                            className="sr-only"
                                        >
                                            Number of posts
                                        </Label>
                                        <input
                                            id={`${id}-count`}
                                            type="number"
                                            inputMode="numeric"
                                            min={1}
                                            max={500}
                                            data-test="repeat-count"
                                            value={
                                                Number.isNaN(value.count)
                                                    ? ''
                                                    : value.count
                                            }
                                            disabled={disabled}
                                            onChange={(event) =>
                                                onChange({
                                                    ...value,
                                                    count: event.target
                                                        .valueAsNumber,
                                                })
                                            }
                                            className={cn(
                                                fieldClass,
                                                'h-10 w-20 border px-3 font-mono text-[15px] outline-none md:text-[15px]',
                                            )}
                                        />
                                        posts
                                    </span>
                                )}
                                {value.ends === 'on_date' && (
                                    <>
                                        <Label
                                            htmlFor={`${id}-until`}
                                            className="sr-only"
                                        >
                                            Last day
                                        </Label>
                                        <input
                                            id={`${id}-until`}
                                            type="date"
                                            data-test="repeat-until"
                                            value={value.until}
                                            min={
                                                isDayKey(first)
                                                    ? first
                                                    : undefined
                                            }
                                            disabled={disabled}
                                            onChange={(event) =>
                                                onChange({
                                                    ...value,
                                                    until: event.target.value,
                                                })
                                            }
                                            className={cn(
                                                fieldClass,
                                                'h-10 border px-3 font-mono text-[15px] [color-scheme:dark] outline-none md:text-[15px]',
                                            )}
                                        />
                                    </>
                                )}
                            </div>

                            <FieldError message={problem ?? undefined} />

                            <p
                                data-test="repeat-summary"
                                className="text-[13px] text-pretty text-muted-foreground"
                            >
                                <span className="font-medium text-foreground">
                                    {summary(value, date, time, queue)}.
                                </span>{' '}
                                {!editing &&
                                    isDayKey(first) &&
                                    first !== date && (
                                        <>First post: {fullDay(first)}. </>
                                    )}
                                {queue &&
                                    'On each of its days the post goes into the first slot that is still free, on that day or after it. '}
                                Each one is its own post on Plan, so you can
                                edit or skip any of them.
                            </p>
                        </div>
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}
