import {
    CircleAlert,
    CircleCheck,
    CirclePause,
    Clock,
    LoaderCircle,
    PencilLine,
    RotateCw,
    Trash2,
    TriangleAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { Post, PostStatus, PostTarget, PostTargetStatus } from '@/types';

export type StatusTone = {
    /** CSS colour of the icon and label. */
    color: string;
    icon: LucideIcon;
    /** The icon turns (publishing, retrying). */
    spin?: boolean;
};

const tones: Record<PostStatus | PostTargetStatus | 'held', StatusTone> = {
    draft: { color: 'var(--color-muted-foreground)', icon: PencilLine },
    scheduled: { color: 'var(--color-channels)', icon: Clock },
    publishing: { color: 'var(--color-plan)', icon: LoaderCircle, spin: true },
    retrying: { color: 'var(--color-warn)', icon: RotateCw, spin: true },
    published: { color: 'var(--color-ok)', icon: CircleCheck },
    partial: { color: 'var(--color-warn)', icon: TriangleAlert },
    failed: { color: 'var(--color-bad)', icon: CircleAlert },
    removed: { color: 'var(--color-muted-foreground)', icon: Trash2 },
    held: { color: 'var(--color-warn)', icon: CirclePause },
};

/** How a post's status looks: always an icon and words, never colour alone. */
export function postTone(post: Pick<Post, 'status' | 'held'>): StatusTone {
    return post.held && post.status === 'scheduled'
        ? tones.held
        : tones[post.status];
}

/** "Scheduled", or "On hold" when a channel is waiting. */
export function postLabel(
    post: Pick<Post, 'status' | 'status_label' | 'held'>,
): string {
    return post.held && post.status === 'scheduled'
        ? 'On hold'
        : post.status_label;
}

export function targetTone(
    target: Pick<PostTarget, 'status' | 'held'>,
): StatusTone {
    return target.held ? tones.held : tones[target.status];
}

export function targetLabel(
    target: Pick<PostTarget, 'status' | 'status_label' | 'held'>,
): string {
    return target.held ? 'On hold' : target.status_label;
}

/**
 * Holds that only the workspace's plan ends: the platform is not part of the
 * plan, the channel was paused because the plan has no room for it, or the
 * post is beyond the plan's posts for its month. The way out is the plans
 * (or, for a paused channel, the Channels screen).
 */
const planHolds: ReadonlySet<string> = new Set([
    'connector_not_in_plan',
    'channel_over_plan',
    'plan_post_limit',
]);

export function isPlanHold(target: Pick<PostTarget, 'hold'>): boolean {
    return target.hold !== null && planHolds.has(target.hold.reason);
}

/**
 * A hold that ends by itself within the next two minutes: the channel is
 * busy with another post, or a short platform limit. The post is worth
 * asking about again; it will go out without anyone doing anything.
 */
export function isBriefHold(
    target: Pick<PostTarget, 'held' | 'hold'>,
    now: number,
): boolean {
    return (
        target.held &&
        !!target.hold?.until &&
        new Date(target.hold.until).getTime() <= now + 120_000
    );
}

/** Channels of a post that need a person: held, retrying or failed, with their sentence. */
export function problemsOf(post: Post): {
    target: PostTarget;
    kind: 'held' | 'failed' | 'retrying';
    message: string;
}[] {
    const problems: ReturnType<typeof problemsOf> = [];

    for (const target of post.targets) {
        if (target.held && target.hold) {
            problems.push({
                target,
                kind: 'held',
                message: target.hold.message,
            });
        } else if (target.status === 'failed') {
            problems.push({
                target,
                kind: 'failed',
                message:
                    target.error?.message ??
                    `${target.channel.name} did not accept this post.`,
            });
        } else if (target.status === 'retrying') {
            problems.push({
                target,
                kind: 'retrying',
                message:
                    target.error?.message ??
                    `${target.channel.name} is not responding. We will try again.`,
            });
        }
    }

    return problems;
}

/**
 * A post whose status can still change on its own, so the server is worth
 * asking again: it is going out, its time has come (or is a minute away), or
 * something it does after publishing is on its way.
 */
export function isLive(post: Post, now: number): boolean {
    if (post.status === 'publishing') {
        return true;
    }

    // A first comment or a retried action that is on its way right now.
    if (
        post.targets.some((target) =>
            target.after_publish.some((run) => run.status === 'running'),
        )
    ) {
        return true;
    }

    // Waiting a moment behind another post of the same channel: it goes out by itself.
    if (post.targets.some((target) => isBriefHold(target, now))) {
        return true;
    }

    return (
        post.status === 'scheduled' &&
        !post.held &&
        post.scheduled_at !== null &&
        new Date(post.scheduled_at).getTime() <= now + 60_000
    );
}
