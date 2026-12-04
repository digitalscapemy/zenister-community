/**
 * Days and times in the workspace's timezone, with the platform's own Intl.
 *
 * A "day key" is `YYYY-MM-DD` and a "wall time" is `YYYY-MM-DDTHH:mm`: what
 * a clock on the workspace's wall shows. The server turns a wall time plus
 * the timezone into the exact instant, so no offset maths happens here.
 */

const partsCache = new Map<string, Intl.DateTimeFormat>();

function partsFormat(timezone: string): Intl.DateTimeFormat {
    let format = partsCache.get(timezone);

    if (!format) {
        format = new Intl.DateTimeFormat('en-CA', {
            timeZone: timezone,
            hourCycle: 'h23',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
        });
        partsCache.set(timezone, format);
    }

    return format;
}

/** The wall time (`YYYY-MM-DDTHH:mm`) of an instant in a timezone. */
export function wallTime(instant: Date | string, timezone: string): string {
    const date = typeof instant === 'string' ? new Date(instant) : instant;
    const parts: Record<string, string> = {};

    for (const part of partsFormat(timezone).formatToParts(date)) {
        parts[part.type] = part.value;
    }

    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export function dayKeyOf(instant: Date | string, timezone: string): string {
    return wallTime(instant, timezone).slice(0, 10);
}

export function timeOf(instant: Date | string, timezone: string): string {
    return wallTime(instant, timezone).slice(11);
}

export function todayKey(timezone: string, now: Date = new Date()): string {
    return dayKeyOf(now, timezone);
}

/** A day key as a Date at UTC midnight: only for arithmetic and formatting with `timeZone: 'UTC'`. */
function asUtc(day: string): Date {
    const [year, month, date] = day.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, date));
}

function toKey(date: Date): string {
    return date.toISOString().slice(0, 10);
}

export function addDays(day: string, amount: number): string {
    const date = asUtc(day);
    date.setUTCDate(date.getUTCDate() + amount);

    return toKey(date);
}

export function addMonths(day: string, amount: number): string {
    const date = asUtc(day);
    date.setUTCDate(1);
    date.setUTCMonth(date.getUTCMonth() + amount);

    return toKey(date);
}

/** Monday of the week a day is in. */
export function startOfWeek(day: string): string {
    return addDays(day, -((asUtc(day).getUTCDay() + 6) % 7));
}

export function startOfMonth(day: string): string {
    return `${day.slice(0, 8)}01`;
}

/** The seven days of the week a day is in, Monday first. */
export function weekOf(day: string): string[] {
    const monday = startOfWeek(day);

    return Array.from({ length: 7 }, (_, index) => addDays(monday, index));
}

/** Every day shown on a month grid: whole weeks, Monday first. */
export function monthGrid(day: string): string[] {
    const first = startOfWeek(startOfMonth(day));
    const last = addDays(startOfMonth(addMonths(day, 1)), -1);
    const days: string[] = [];

    for (let cursor = first; cursor <= last || days.length % 7 !== 0;) {
        days.push(cursor);
        cursor = addDays(cursor, 1);
    }

    return days;
}

const formats = {
    weekday: new Intl.DateTimeFormat('en-GB', {
        timeZone: 'UTC',
        weekday: 'short',
    }),
    weekdayLong: new Intl.DateTimeFormat('en-GB', {
        timeZone: 'UTC',
        weekday: 'long',
    }),
    dayMonth: new Intl.DateTimeFormat('en-GB', {
        timeZone: 'UTC',
        day: 'numeric',
        month: 'short',
    }),
    full: new Intl.DateTimeFormat('en-GB', {
        timeZone: 'UTC',
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }),
    monthYear: new Intl.DateTimeFormat('en-GB', {
        timeZone: 'UTC',
        month: 'long',
        year: 'numeric',
    }),
    range: new Intl.DateTimeFormat('en-GB', {
        timeZone: 'UTC',
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    }),
};

/** "Wed" */
export const weekdayShort = (day: string) => formats.weekday.format(asUtc(day));

/** "Wednesday" */
export const weekdayLong = (day: string) =>
    formats.weekdayLong.format(asUtc(day));

/** "25 Nov" */
export const dayMonth = (day: string) => formats.dayMonth.format(asUtc(day));

/** "Wed, 25 Nov 2026" */
export const fullDay = (day: string) => formats.full.format(asUtc(day));

/** "November 2026" */
export const monthYear = (day: string) => formats.monthYear.format(asUtc(day));

/** "23 – 29 Nov 2026" */
export const dayRange = (from: string, to: string) =>
    formats.range.formatRange(asUtc(from), asUtc(to));

export const dayNumber = (day: string) => Number(day.slice(8));

/** "Today", "Tomorrow", "Yesterday", or nothing. */
export function relativeDay(day: string, today: string): string | null {
    if (day === today) {
        return 'Today';
    }

    if (day === addDays(today, 1)) {
        return 'Tomorrow';
    }

    if (day === addDays(today, -1)) {
        return 'Yesterday';
    }

    return null;
}

/** "Tomorrow, 09:00" or "Wed, 2 Dec 2026, 09:00", for a wall time. */
export function describeWall(wall: string, today: string): string {
    const day = wall.slice(0, 10);
    const time = wall.slice(11, 16);

    return `${relativeDay(day, today) ?? fullDay(day)}, ${time}`;
}

/** "Asia/Kuala_Lumpur (GMT+8)" */
export function timezoneLabel(
    timezone: string,
    now: Date = new Date(),
): string {
    try {
        const offset = new Intl.DateTimeFormat('en-GB', {
            timeZone: timezone,
            timeZoneName: 'shortOffset',
        })
            .formatToParts(now)
            .find((part) => part.type === 'timeZoneName')?.value;

        return offset ? `${timezone} (${offset})` : timezone;
    } catch {
        return timezone;
    }
}

/** Whether a wall time is still ahead of now in that timezone. */
export function isFuture(
    wall: string,
    timezone: string,
    now: Date = new Date(),
): boolean {
    return wall > wallTime(now, timezone);
}

export const isDayKey = (value: unknown): value is string =>
    typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value);

export const isClock = (value: unknown): value is string =>
    typeof value === 'string' && /^([01]\d|2[0-3]):[0-5]\d$/.test(value);
