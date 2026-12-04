import { Globe } from 'lucide-react';
import { useId } from 'react';
import { Label } from '@/components/ui/label';
import { FieldError, fieldClass } from '@/components/zen/form';
import {
    addDays,
    isClock,
    isDayKey,
    isFuture,
    startOfWeek,
    timezoneLabel,
    todayKey,
    wallTime,
} from '@/features/posts/time';
import { cn } from '@/lib/utils';

export type ScheduleValue = {
    /** `YYYY-MM-DD`, or empty while nothing is picked. */
    date: string;
    /** `HH:mm` */
    time: string;
};

/** The wall time to send (`2026-12-01T09:00`), or null while it is incomplete. */
export function toWall(value: ScheduleValue): string | null {
    return isDayKey(value.date) && isClock(value.time)
        ? `${value.date}T${value.time}`
        : null;
}

/** What is wrong with the picked time, in words; null when it can be used. */
export function scheduleProblem(
    value: ScheduleValue,
    timezone: string,
): string | null {
    const wall = toWall(value);

    if (wall === null) {
        return 'Pick a date and a time.';
    }

    if (!isFuture(wall, timezone)) {
        return 'That time has already passed. Pick a later one.';
    }

    return null;
}

/** One hour from now in the workspace, rounded up to the next five minutes. */
function inAnHour(timezone: string): ScheduleValue {
    const later = new Date(Date.now() + 60 * 60 * 1000);
    later.setMinutes(Math.ceil(later.getMinutes() / 5) * 5, 0, 0);

    const wall = wallTime(later, timezone);

    return { date: wall.slice(0, 10), time: wall.slice(11) };
}

function quickPicks(
    timezone: string,
): { label: string; value: ScheduleValue }[] {
    const today = todayKey(timezone);
    const tomorrow = addDays(today, 1);
    const monday = addDays(startOfWeek(today), 7);

    const picks = [
        { label: 'In 1 hour', value: inAnHour(timezone) },
        { label: 'Today 18:00', value: { date: today, time: '18:00' } },
        { label: 'Tomorrow 09:00', value: { date: tomorrow, time: '09:00' } },
        { label: 'Tomorrow 18:00', value: { date: tomorrow, time: '18:00' } },
        { label: 'Next Monday 09:00', value: { date: monday, time: '09:00' } },
    ];

    return picks.filter(
        (pick, index) =>
            scheduleProblem(pick.value, timezone) === null &&
            // "Next Monday" is tomorrow on a Sunday.
            picks.findIndex(
                (other) =>
                    other.value.date === pick.value.date &&
                    other.value.time === pick.value.time,
            ) === index,
    );
}

type Props = {
    value: ScheduleValue;
    onChange: (value: ScheduleValue) => void;
    timezone: string;
    /** Shown under the fields in place of the built-in check. */
    error?: string | null;
    /** Hide the "already passed" note until the person has picked something. */
    quiet?: boolean;
    disabled?: boolean;
};

/**
 * Date and time for a post, always in the workspace's timezone, which is
 * named next to the fields. Quick picks fill both at once.
 */
export function ScheduleFields({
    value,
    onChange,
    timezone,
    error,
    quiet = false,
    disabled = false,
}: Props) {
    const id = useId();
    const picks = quickPicks(timezone);
    const problem =
        error ??
        (quiet && toWall(value) === null
            ? null
            : scheduleProblem(value, timezone));

    return (
        <div className="grid gap-3">
            <div className="grid grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] gap-2.5">
                <div className="grid gap-1.5">
                    <Label htmlFor={`${id}-date`} className="text-sm">
                        Date
                    </Label>
                    <input
                        id={`${id}-date`}
                        type="date"
                        data-test="schedule-date"
                        value={value.date}
                        min={todayKey(timezone)}
                        disabled={disabled}
                        aria-invalid={problem !== null}
                        aria-describedby={`${id}-zone`}
                        onChange={(event) =>
                            onChange({ ...value, date: event.target.value })
                        }
                        className={cn(
                            fieldClass,
                            'w-full min-w-0 border font-mono text-[15px] [color-scheme:dark] outline-none disabled:opacity-50 md:text-[15px]',
                        )}
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor={`${id}-time`} className="text-sm">
                        Time
                    </Label>
                    <input
                        id={`${id}-time`}
                        type="time"
                        data-test="schedule-time"
                        value={value.time}
                        step={300}
                        disabled={disabled}
                        aria-invalid={problem !== null}
                        aria-describedby={`${id}-zone`}
                        onChange={(event) =>
                            onChange({ ...value, time: event.target.value })
                        }
                        className={cn(
                            fieldClass,
                            'w-full min-w-0 border font-mono text-[15px] [color-scheme:dark] outline-none disabled:opacity-50 md:text-[15px]',
                        )}
                    />
                </div>
            </div>

            <p
                id={`${id}-zone`}
                data-test="schedule-timezone"
                className="flex items-center gap-1.5 font-mono text-xs text-muted-foreground"
            >
                <Globe className="size-3.5 shrink-0" />
                <span className="min-w-0 break-words">
                    Workspace time: {timezoneLabel(timezone)}
                </span>
            </p>

            <FieldError message={problem ?? undefined} />

            {picks.length > 0 && (
                <div
                    className="flex flex-wrap gap-2"
                    role="group"
                    aria-label="Quick picks"
                >
                    {picks.map((pick) => {
                        const active =
                            pick.value.date === value.date &&
                            pick.value.time === value.time;

                        return (
                            <button
                                key={pick.label}
                                type="button"
                                disabled={disabled}
                                aria-pressed={active}
                                onClick={() => onChange(pick.value)}
                                className={cn(
                                    'h-10 rounded-full border px-3.5 text-sm font-medium transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-50',
                                    active
                                        ? 'border-transparent bg-foreground text-background'
                                        : 'border-white/10 bg-panel-2 text-foreground hover:bg-accent',
                                )}
                            >
                                {pick.label}
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
