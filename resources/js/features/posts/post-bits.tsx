import { FileText, Film, Layers, Repeat } from 'lucide-react';
import { useState } from 'react';
import { PlatformIcon, platformName } from '@/components/zen/platform-icon';
import {
    postLabel,
    postTone,
    targetLabel,
    targetTone,
} from '@/features/posts/status';
import type { StatusTone } from '@/features/posts/status';
import { cn } from '@/lib/utils';
import type { Post, PostMediaRef, PostTarget } from '@/types';

/** Whether a post has a file to show as its picture (text-only posts have none). */
export function hasArt(post: Pick<Post, 'media'>): boolean {
    return post.media.length > 0;
}

/** The address of a small picture for an attached file, when it has one. */
export function thumbnailOf(media: PostMediaRef | undefined): string | null {
    const file = media?.file;

    if (!file) {
        return null;
    }

    return (
        file.thumbnail_url ??
        (file.kind === 'image' || file.kind === 'gif' ? file.url : null)
    );
}

type ArtProps = {
    post: Pick<Post, 'id' | 'media' | 'chain' | 'text'>;
    className?: string;
};

/** A post's picture: its first file. Nothing for a text-only post; a plain tile with an icon when the file has no thumbnail. */
export function PostArt({ post, className }: ArtProps) {
    const [failed, setFailed] = useState(false);
    const first = post.media[0];
    const source = failed ? null : thumbnailOf(first);
    const kind = first?.file?.kind;
    const extra = post.media.length - 1;

    if (!hasArt(post)) {
        return null;
    }

    return (
        <span
            aria-hidden
            className={cn(
                'relative block shrink-0 overflow-hidden rounded-[14px] border border-white/10 bg-panel-2',
                className,
            )}
        >
            {source && (
                <img
                    src={source}
                    alt=""
                    loading="lazy"
                    draggable={false}
                    onError={() => setFailed(true)}
                    className="size-full object-cover"
                />
            )}
            {!source && kind === 'video' && (
                <Film className="absolute inset-0 m-auto size-5 text-muted-foreground" />
            )}
            {!source && kind === 'document' && (
                <FileText className="absolute inset-0 m-auto size-5 text-muted-foreground" />
            )}
            {extra > 0 && (
                <span className="absolute top-1 right-1 rounded-full bg-black/70 px-1.5 font-mono text-[10px] font-medium text-white">
                    +{extra}
                </span>
            )}
            {post.chain.length > 0 && (
                <span className="absolute bottom-1 left-1 grid size-5 place-items-center rounded-full bg-black/70 text-white">
                    <Layers className="size-3" />
                </span>
            )}
        </span>
    );
}

function Chip({
    tone,
    label,
    size = 'md',
    className,
}: {
    tone: StatusTone;
    label: string;
    size?: 'sm' | 'md';
    className?: string;
}) {
    const Icon = tone.icon;

    return (
        <span
            data-test="status-chip"
            className={cn(
                'inline-flex shrink-0 items-center gap-1.5 rounded-full border border-white/10 bg-[rgb(10_10_12/0.72)] font-semibold whitespace-nowrap',
                size === 'sm'
                    ? 'h-6 px-2 text-[11.5px]'
                    : 'h-8 px-3 text-[13px]',
                className,
            )}
            style={{ color: tone.color }}
        >
            <Icon
                className={cn(
                    size === 'sm' ? 'size-3' : 'size-3.5',
                    tone.spin && 'motion-safe:animate-spin',
                )}
            />
            {label}
        </span>
    );
}

/** A post's status: icon and words in the status colour. */
export function PostStatusChip({
    post,
    size,
    className,
}: {
    post: Pick<Post, 'status' | 'status_label' | 'held'>;
    size?: 'sm' | 'md';
    className?: string;
}) {
    return (
        <Chip
            tone={postTone(post)}
            label={postLabel(post)}
            size={size}
            className={className}
        />
    );
}

/**
 * Marks a post as one occurrence of a repeating post. With `label`, the
 * rule is written out ("Weekly on Mon, Thu at 09:00"); without, it is an
 * icon that names the rule on hover and for screen readers.
 */
export function RepeatMark({
    series,
    label = false,
    className,
}: {
    series: Post['series'];
    label?: boolean;
    className?: string;
}) {
    if (!series) {
        return null;
    }

    const stopped = series.status === 'ended';
    const text = stopped
        ? `Was part of a repeating post (${series.summary})`
        : `Repeats: ${series.summary}`;

    return (
        <span
            data-test="repeat-mark"
            title={label ? undefined : text}
            className={cn(
                'inline-flex shrink-0 items-center gap-1',
                stopped ? 'text-muted-foreground' : 'text-plan',
                className,
            )}
        >
            <Repeat aria-hidden className="size-3.5" />
            {label ? (
                <span>{stopped ? 'Repeat stopped' : series.summary}</span>
            ) : (
                <span className="sr-only">{text}</span>
            )}
        </span>
    );
}

export function TargetStatusChip({
    target,
    size,
}: {
    target: Pick<PostTarget, 'status' | 'status_label' | 'held'>;
    size?: 'sm' | 'md';
}) {
    return (
        <Chip
            tone={targetTone(target)}
            label={targetLabel(target)}
            size={size}
        />
    );
}

/**
 * The channels a post goes to, as overlapping platform tiles. A channel
 * that failed or waits gets a ring, and every channel is named with its
 * status for screen readers and on hover.
 */
export function ChannelStack({
    targets,
    max = 5,
    className,
}: {
    targets: PostTarget[];
    max?: number;
    className?: string;
}) {
    const shown = targets.slice(0, max);
    const more = targets.length - shown.length;

    if (targets.length === 0) {
        return (
            <span
                className={cn('text-[13px] text-muted-foreground', className)}
            >
                No channels yet
            </span>
        );
    }

    return (
        <ul
            className={cn('flex items-center', className)}
            aria-label="Channels"
        >
            {shown.map((target, index) => {
                const label = `${target.channel.name} (${platformName(target.platform)}): ${targetLabel(target)}`;

                return (
                    <li
                        key={target.id}
                        title={label}
                        className={cn('relative', index > 0 && '-ml-1.5')}
                    >
                        <PlatformIcon
                            platform={target.platform}
                            size="sm"
                            className={cn(
                                'rounded-[7px] ring-2 ring-panel',
                                target.status === 'failed' && 'ring-bad',
                                (target.held || target.status === 'retrying') &&
                                    'ring-warn',
                            )}
                        />
                        <span className="sr-only">{label}</span>
                    </li>
                );
            })}
            {more > 0 && (
                <li className="ml-1.5 font-mono text-xs text-muted-foreground">
                    +{more}
                </li>
            )}
        </ul>
    );
}

/** A channel's picture with its platform badge. */
export function ChannelAvatar({
    channel,
    size = 'md',
}: {
    channel: { name: string; platform: string; avatar_url: string | null };
    size?: 'sm' | 'md';
}) {
    const [failed, setFailed] = useState(false);
    const box = size === 'sm' ? 'size-8' : 'size-11';
    const initials = channel.name
        .split(/\s+/)
        .slice(0, 2)
        .map((word) => word[0]?.toUpperCase() ?? '')
        .join('');

    return (
        <span className="relative shrink-0">
            {channel.avatar_url && !failed ? (
                <img
                    src={channel.avatar_url}
                    alt=""
                    referrerPolicy="no-referrer"
                    onError={() => setFailed(true)}
                    className={cn(box, 'rounded-full bg-panel-2 object-cover')}
                />
            ) : (
                <span
                    aria-hidden
                    className={cn(
                        box,
                        'grid place-items-center rounded-full bg-white/10 font-display font-extrabold text-muted-foreground',
                        size === 'sm' ? 'text-xs' : 'text-sm',
                    )}
                >
                    {initials}
                </span>
            )}
            <PlatformIcon
                platform={channel.platform}
                size="sm"
                className={cn(
                    'absolute -right-1 -bottom-1 ring-2 ring-panel',
                    size === 'sm' && 'size-4 rounded-[5px] [&>svg]:size-2.5',
                )}
            />
        </span>
    );
}
