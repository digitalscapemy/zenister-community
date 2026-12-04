import type { InsightsChannel, MetricKey, RangePreset } from './types';

export const METRICS: { key: MetricKey; label: string }[] = [
    { key: 'impressions', label: 'Impressions' },
    { key: 'reach', label: 'Reach' },
    { key: 'engagement', label: 'Engagement' },
    { key: 'clicks', label: 'Clicks' },
    { key: 'followers', label: 'Followers' },
];

export const PRESETS: { value: RangePreset; label: string }[] = [
    { value: '7d', label: 'Last 7 days' },
    { value: '30d', label: 'Last 30 days' },
    { value: '90d', label: 'Last 90 days' },
    { value: 'this_month', label: 'This month' },
    { value: 'last_month', label: 'Last month' },
];

export const metricLabel = (key: MetricKey): string =>
    METRICS.find((metric) => metric.key === key)?.label ?? key;

const compact = new Intl.NumberFormat('en', {
    notation: 'compact',
    maximumFractionDigits: 1,
});
const full = new Intl.NumberFormat('en');
const percent = new Intl.NumberFormat('en', {
    style: 'percent',
    maximumFractionDigits: 1,
});

/** "12.4K". A metric nobody reported is a dash, never 0. */
export const short = (value: number | null | undefined): string =>
    value === null || value === undefined ? '—' : compact.format(value);

/** "12,431". */
export const exact = (value: number | null | undefined): string =>
    value === null || value === undefined ? '—' : full.format(value);

export const rate = (value: number | null | undefined): string =>
    value === null || value === undefined ? '—' : percent.format(value);

export const signed = (value: number): string =>
    `${value > 0 ? '+' : value < 0 ? '−' : ''}${compact.format(Math.abs(value))}`;

export type Delta = {
    /** "+12.4%", "−3%", "New". */
    text: string;
    direction: 'up' | 'down' | 'flat';
};

/** How a number moved against the period before. Null when either side is unknown. */
export function delta(
    current: number | null | undefined,
    previous: number | null | undefined,
): Delta | null {
    if (
        current === null ||
        current === undefined ||
        previous === null ||
        previous === undefined
    ) {
        return null;
    }

    if (previous === 0) {
        return current === 0
            ? { text: '0%', direction: 'flat' }
            : { text: 'New', direction: 'up' };
    }

    const change = (current - previous) / previous;
    const direction = change > 0 ? 'up' : change < 0 ? 'down' : 'flat';

    return {
        text: `${change > 0 ? '+' : change < 0 ? '−' : ''}${percent.format(Math.abs(change))}`,
        direction,
    };
}

const asUtc = (day: string) => new Date(`${day}T00:00:00Z`);

const dayFormat = new Intl.DateTimeFormat('en', {
    day: 'numeric',
    month: 'short',
    timeZone: 'UTC',
});
const longDayFormat = new Intl.DateTimeFormat('en', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
});

/** "24 Nov" for a `YYYY-MM-DD` day. */
export const dayLabel = (day: string): string => dayFormat.format(asUtc(day));

/** "Tue, 24 Nov 2026". */
export const longDay = (day: string): string =>
    longDayFormat.format(asUtc(day));

/** "Synced 06:10" or "Synced 24 Nov, 06:10", in the workspace's timezone. */
export function syncedLabel(
    at: string | null,
    timezone: string,
    now: Date = new Date(),
): string {
    if (!at) {
        return 'Not synced yet';
    }

    const date = new Date(at);
    const day = new Intl.DateTimeFormat('en-CA', { timeZone: timezone });
    const time = new Intl.DateTimeFormat('en', {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZone: timezone,
    }).format(date);

    if (day.format(date) === day.format(now)) {
        return `Synced ${time}`;
    }

    const when = new Intl.DateTimeFormat('en', {
        day: 'numeric',
        month: 'short',
        timeZone: timezone,
    }).format(date);

    return `Synced ${when}, ${time}`;
}

/** "24 Nov 2026, 09:00" for an instant, in the workspace's timezone. */
export function instantLabel(at: string | null, timezone: string): string {
    if (!at) {
        return '—';
    }

    return new Intl.DateTimeFormat('en', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZone: timezone,
    }).format(new Date(at));
}

export const WEEKDAYS = [
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
    'Sunday',
];

/** "Tuesday" for 2 (1 = Monday to 7 = Sunday). */
export const weekdayName = (weekday: number): string =>
    WEEKDAYS[weekday - 1] ?? String(weekday);

/** "09:00" for 9. */
export const hourLabel = (hour: number): string =>
    `${String(hour).padStart(2, '0')}:00`;

/** "2.1×" for a score against the usual post. */
export const times = (score: number): string =>
    `${score.toFixed(score >= 10 ? 0 : 1)}×`;

/** Today as `YYYY-MM-DD` in a timezone. */
export function todayIn(timezone: string, now: Date = new Date()): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(now);
}

/** A `YYYY-MM-DD` day moved by a number of days. */
export function shiftDay(day: string, days: number): string {
    const date = asUtc(day);

    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
}

/** The first day each preset covers, given today. */
export function presetStart(preset: RangePreset, today: string): string | null {
    switch (preset) {
        case '7d':
            return shiftDay(today, -6);
        case '30d':
            return shiftDay(today, -29);
        case '90d':
            return shiftDay(today, -89);
        case 'this_month':
            return `${today.slice(0, 8)}01`;
        case 'last_month': {
            const date = asUtc(`${today.slice(0, 8)}01`);

            date.setUTCMonth(date.getUTCMonth() - 1);

            return date.toISOString().slice(0, 10);
        }
        default:
            return null;
    }
}

/**
 * What a number really is on a channel's platform, when that is not what
 * its column says ("Video views" under Impressions for YouTube). Null when
 * the platform has nothing to add, or does not report the metric at all.
 */
export function meaning(
    channel: Pick<InsightsChannel, 'reported' | 'notes'> | null | undefined,
    metric: string,
): string | null {
    if (!channel || !channel.reported.includes(metric as MetricKey)) {
        return null;
    }

    const note = channel.notes[metric as MetricKey];

    return note ? note.replace(/\.$/, '') : null;
}

/**
 * Whether a channel's numbers only start inside the days shown, because
 * its platform keeps no history: the days before its first sync are
 * empty, not zero.
 */
export function startsLate(
    channel: Pick<InsightsChannel, 'history_days' | 'first_day'>,
    from: string,
): boolean {
    return (
        channel.history_days === 0 &&
        channel.first_day !== null &&
        channel.first_day > from
    );
}
