import { AtSign, MessageCircle, MessageSquareText, Star } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { cn } from '@/lib/utils';
import { initialsOf, KIND_LABEL } from './format';
import type { InboxKind } from './types';

const KIND_ICON = {
    comment: MessageSquareText,
    dm: MessageCircle,
    review: Star,
    mention: AtSign,
} as const;

/** A person's picture, or their initials when the platform gave none. */
export function PersonAvatar({
    name,
    src,
    platform,
    size = 'md',
}: {
    name: string;
    src: string | null;
    /** Shown as a small badge: where the conversation happens. */
    platform?: string;
    size?: 'sm' | 'md' | 'lg';
}) {
    const [failed, setFailed] = useState(false);
    const box = {
        sm: 'size-8 text-xs',
        md: 'size-11 text-sm',
        lg: 'size-12 text-base',
    }[size];

    return (
        <span className="relative shrink-0">
            {src && !failed ? (
                <img
                    src={src}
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
                    )}
                >
                    {initialsOf(name)}
                </span>
            )}
            {platform && (
                <PlatformIcon
                    platform={platform}
                    size="sm"
                    className="absolute -right-1 -bottom-1 size-4 rounded-[5px] ring-2 ring-panel"
                />
            )}
        </span>
    );
}

/** What kind of conversation this is, as a small label with an icon. */
export function KindLabel({
    kind,
    className,
}: {
    kind: InboxKind;
    className?: string;
}) {
    const Icon = KIND_ICON[kind];

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 font-mono text-[11px] tracking-wide text-muted-foreground uppercase',
                className,
            )}
        >
            <Icon aria-hidden className="size-3" />
            {KIND_LABEL[kind]}
        </span>
    );
}

/** A review's rating: five stars, the given number filled. */
export function Stars({
    rating,
    className,
}: {
    rating: number;
    className?: string;
}) {
    return (
        <span
            role="img"
            aria-label={`${rating} out of 5 stars`}
            className={cn('inline-flex items-center gap-0.5', className)}
        >
            {[1, 2, 3, 4, 5].map((star) => (
                <Star
                    key={star}
                    aria-hidden
                    className={cn(
                        'size-3.5',
                        star <= rating
                            ? 'fill-warn text-warn'
                            : 'text-white/20',
                    )}
                />
            ))}
        </span>
    );
}

/** A filter chip: a pill that is either on or off. */
export function Chip({
    active,
    onClick,
    children,
    small = false,
    ...props
}: {
    active: boolean;
    onClick: () => void;
    children: ReactNode;
    /** A lower chip, for a row that must stay one line. */
    small?: boolean;
    'data-test'?: string;
}) {
    return (
        <button
            type="button"
            aria-pressed={active}
            onClick={onClick}
            className={cn(
                'shrink-0 rounded-full border text-sm font-semibold whitespace-nowrap transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                small ? 'h-8 px-3' : 'h-9 px-3.5',
                active
                    ? 'border-inbox bg-inbox text-primary-foreground'
                    : 'border-white/10 bg-panel-2 text-muted-foreground hover:text-foreground',
            )}
            {...props}
        >
            {children}
        </button>
    );
}
