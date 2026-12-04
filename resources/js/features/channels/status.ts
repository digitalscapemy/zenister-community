import type { Channel } from '@/types';

export type Health = {
    label: string;
    /** CSS colour of the dot and the text. */
    color: string;
    /** One sentence about what is wrong, when something is. */
    detail: string | null;
};

const DAY = 86_400_000;

const reasons: Record<string, string> = {
    token_revoked: 'Access was removed or has expired on the platform.',
    token_expired: 'The access this channel was given has run out.',
    token_missing: 'The saved access for this channel is gone.',
    bot_removed: 'The Zenister bot is no longer in this chat.',
    permission_missing: 'A permission this channel needs is missing.',
    account_mismatch: 'The signed-in account no longer manages this channel.',
};

/**
 * Paused by Zenister because the workspace has more channels than its plan
 * includes (`statusReason: 'plan_limit'`), not by a person. It resumes by
 * itself when the plan has room, or when someone resumes it after making
 * room.
 */
export function isPausedForPlan(
    channel: Pick<Channel, 'status' | 'statusReason'>,
): boolean {
    return channel.status === 'paused' && channel.statusReason === 'plan_limit';
}

/** The health chip of a channel: what it says and why. Never colour alone. */
export function healthOf(channel: Channel, now: number): Health {
    if (channel.status === 'reconnect_required') {
        return {
            label: 'Needs reconnect',
            color: 'var(--color-bad)',
            detail:
                (channel.statusReason && reasons[channel.statusReason]) ??
                channel.lastHealthError ??
                'This channel has to be connected again.',
        };
    }

    if (isPausedForPlan(channel)) {
        return {
            label: 'Paused by plan',
            color: 'var(--color-warn)',
            detail: 'This workspace has more channels than its plan includes, so this one is paused and its posts wait. To keep it, pause or disconnect another channel first, then resume this one.',
        };
    }

    if (channel.status === 'paused') {
        return {
            label: 'Paused',
            color: 'var(--color-muted-foreground)',
            detail: 'Posts for this channel wait until you resume it.',
        };
    }

    if (channel.expiresAt) {
        const days = Math.ceil(
            (new Date(channel.expiresAt).getTime() - now) / DAY,
        );

        if (days <= 7) {
            return {
                label: 'Expiring',
                color: 'var(--color-warn)',
                detail:
                    days <= 0
                        ? 'Access has run out. Reconnect to keep posting.'
                        : `Access runs out in ${days} day${days === 1 ? '' : 's'}. Reconnect to renew it.`,
            };
        }
    }

    return { label: 'Healthy', color: 'var(--color-ok)', detail: null };
}

const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

/** "5 minutes ago", "yesterday". */
export function timeAgo(iso: string, now: number): string {
    const seconds = Math.round((new Date(iso).getTime() - now) / 1000);
    const steps: [Intl.RelativeTimeFormatUnit, number][] = [
        ['day', 86_400],
        ['hour', 3600],
        ['minute', 60],
    ];

    for (const [unit, size] of steps) {
        if (Math.abs(seconds) >= size) {
            return relative.format(Math.round(seconds / size), unit);
        }
    }

    return 'just now';
}
