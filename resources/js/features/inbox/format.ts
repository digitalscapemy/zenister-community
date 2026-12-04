import type { InboxKind, InboxPerson, InboxThread } from './types';

export const KIND_LABEL: Record<InboxKind, string> = {
    comment: 'Comment',
    dm: 'Message',
    review: 'Review',
    mention: 'Mention',
};

export const KIND_FILTERS: { value: InboxKind | 'all'; label: string }[] = [
    { value: 'all', label: 'All' },
    { value: 'comment', label: 'Comments' },
    { value: 'dm', label: 'Messages' },
    { value: 'review', label: 'Reviews' },
    { value: 'mention', label: 'Mentions' },
];

/** What to call someone the platform told us little about. */
export function personName(person: InboxPerson, fallback = 'Someone'): string {
    return person.name ?? person.handle ?? fallback;
}

export function initialsOf(name: string): string {
    return (
        name
            .replace(/^@/, '')
            .split(/\s+/)
            .slice(0, 2)
            .map((word) => word[0]?.toUpperCase() ?? '')
            .join('') || '?'
    );
}

const clock = new Intl.DateTimeFormat(undefined, {
    hour: 'numeric',
    minute: '2-digit',
});
const shortDay = new Intl.DateTimeFormat(undefined, {
    day: 'numeric',
    month: 'short',
});
const fullMoment = new Intl.DateTimeFormat(undefined, {
    day: 'numeric',
    month: 'short',
    hour: 'numeric',
    minute: '2-digit',
});

/** "now", "4m", "3h", "2d", then a date: short enough for a list row. */
export function shortAgo(iso: string, now: Date = new Date()): string {
    const seconds = Math.max(0, (now.getTime() - Date.parse(iso)) / 1000);

    if (seconds < 60) {
        return 'now';
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)}m`;
    }

    if (seconds < 86400) {
        return `${Math.floor(seconds / 3600)}h`;
    }

    if (seconds < 7 * 86400) {
        return `${Math.floor(seconds / 86400)}d`;
    }

    return shortDay.format(new Date(iso));
}

/** "4 minutes ago", for "Checked …". */
export function longAgo(iso: string, now: Date = new Date()): string {
    const minutes = Math.floor(
        Math.max(0, now.getTime() - Date.parse(iso)) / 60000,
    );

    if (minutes < 1) {
        return 'just now';
    }

    if (minutes < 60) {
        return `${minutes} minute${minutes === 1 ? '' : 's'} ago`;
    }

    const hours = Math.floor(minutes / 60);

    if (hours < 24) {
        return `${hours} hour${hours === 1 ? '' : 's'} ago`;
    }

    return shortDay.format(new Date(iso));
}

/** The time of a message: the clock today, the date and clock otherwise. */
export function messageTime(iso: string, now: Date = new Date()): string {
    const date = new Date(iso);

    return date.toDateString() === now.toDateString()
        ? clock.format(date)
        : fullMoment.format(date);
}

/**
 * Fill a saved reply's variables for this conversation: `{first_name}`,
 * `{name}` and `{channel_name}`. An unknown name leaves a neutral word, so
 * nothing is ever sent with a raw placeholder in it.
 */
export function fillSavedReply(body: string, thread: InboxThread): string {
    const name = thread.participant.name ?? '';
    const first = name.trim().split(/\s+/)[0] ?? '';

    return body
        .replaceAll('{first_name}', first || 'there')
        .replaceAll('{name}', name || 'there')
        .replaceAll('{channel_name}', thread.channel.name);
}

const snoozeMoment = new Intl.DateTimeFormat(undefined, {
    weekday: 'short',
    hour: 'numeric',
    minute: '2-digit',
});

/** When a snoozed conversation comes back: "Tue 9:00", or with the date when it is more than a week away. */
export function snoozeTime(iso: string, now: Date = new Date()): string {
    const date = new Date(iso);

    return date.getTime() - now.getTime() < 6 * 86_400_000
        ? snoozeMoment.format(date)
        : fullMoment.format(date);
}
