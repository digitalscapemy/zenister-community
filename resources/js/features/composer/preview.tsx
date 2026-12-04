import { FileText, Film, ImageOff, TriangleAlert } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { countersFor, issuesOf } from '@/features/composer/draft';
import type { Attachment, Draft } from '@/features/composer/draft';
import { ChannelAvatar, thumbnailOf } from '@/features/posts/post-bits';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { ComposerChannel, PostValidation } from '@/types';

type Props = {
    draft: Draft;
    /** The picked channels. */
    selected: ComposerChannel[];
    validation: PostValidation | null;
    /** The channel on show; `null` = the first picked one. */
    active: string | null;
    onActive: (id: string) => void;
};

function Tile({ attachment }: { attachment: Attachment }) {
    const [failed, setFailed] = useState(false);
    const source = failed ? null : thumbnailOf({ ...attachment, position: 0 });
    const kind = attachment.file?.kind;
    const Icon =
        kind === 'video' ? Film : kind === 'document' ? FileText : ImageOff;

    return source ? (
        <img
            src={source}
            alt={attachment.alt_text ?? attachment.file?.alt_text ?? ''}
            onError={() => setFailed(true)}
            className="size-full object-cover"
        />
    ) : (
        <span className="grid size-full place-items-center bg-white/5 text-muted-foreground">
            <Icon className="size-7" />
            <span className="sr-only">{attachment.file?.name ?? 'File'}</span>
        </span>
    );
}

/** Up to four files as a grid; the rest as a count. */
function MediaGrid({ media }: { media: Attachment[] }) {
    if (media.length === 0) {
        return null;
    }

    const shown = media.slice(0, 4);
    const more = media.length - shown.length;

    return (
        <div
            className={cn(
                'mt-3 grid gap-1 overflow-hidden rounded-[14px]',
                shown.length > 1 && 'grid-cols-2',
            )}
        >
            {shown.map((attachment, index) => (
                <div
                    key={attachment.media_id}
                    className={cn(
                        'relative overflow-hidden bg-panel-2',
                        shown.length === 1 ? 'aspect-[4/5]' : 'aspect-square',
                        shown.length === 3 &&
                            index === 0 &&
                            'col-span-2 aspect-[2/1]',
                    )}
                >
                    <Tile attachment={attachment} />
                    {more > 0 && index === shown.length - 1 && (
                        <span className="absolute inset-0 grid place-items-center bg-black/60 font-display text-2xl font-extrabold">
                            +{more}
                        </span>
                    )}
                </div>
            ))}
        </div>
    );
}

function Body({ text }: { text: string }) {
    return text.trim() === '' ? (
        <p className="text-[15px] text-muted-foreground">
            Your text shows here as you write.
        </p>
    ) : (
        <p className="text-[15px] leading-relaxed break-words whitespace-pre-wrap">
            {text}
        </p>
    );
}

/**
 * How the post reads on one channel: its own text or the main one, its
 * media, and the thread below. A plain card in Zenister's style, not a
 * copy of the platform.
 */
export function Preview({
    draft,
    selected,
    validation,
    active,
    onActive,
}: Props) {
    const channel =
        selected.find((item) => item.id === active) ?? selected[0] ?? null;
    const target = channel
        ? draft.targets.find((item) => item.channel_id === channel.id)
        : undefined;
    const text = target?.text ?? draft.text;
    const counter = channel
        ? countersFor(text, [channel], draft, validation, false)[0]
        : undefined;
    const threads = channel?.features.thread ?? true;

    return (
        <div className="flex w-full flex-col items-center gap-4">
            {selected.length > 1 && (
                <div
                    role="group"
                    aria-label="Preview channel"
                    className="flex max-w-full gap-1 overflow-x-auto rounded-full bg-panel-2 p-1"
                >
                    {selected.map((item) => {
                        const on = item.id === channel?.id;
                        const errors = issuesOf(validation, item.id).filter(
                            (issue) => issue.severity === 'error',
                        ).length;

                        return (
                            <button
                                key={item.id}
                                type="button"
                                aria-pressed={on}
                                data-test="preview-channel"
                                onClick={() => onActive(item.id)}
                                className={cn(
                                    'relative flex h-10 shrink-0 items-center gap-2 rounded-full px-3.5 text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    on
                                        ? 'text-foreground'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {on && (
                                    <motion.span
                                        layoutId="preview-channel"
                                        transition={spring}
                                        className="absolute inset-0 rounded-full bg-[#33363f]"
                                    />
                                )}
                                <PlatformIcon
                                    platform={item.platform}
                                    size="sm"
                                    className="relative size-5 rounded-md"
                                />
                                <span className="relative max-w-32 truncate">
                                    {item.name}
                                </span>
                                {errors > 0 && (
                                    <span className="relative flex items-center gap-0.5 text-bad">
                                        <TriangleAlert className="size-3.5" />
                                        <span className="font-mono text-xs">
                                            {errors}
                                        </span>
                                        <span className="sr-only">
                                            {errors === 1 ? 'issue' : 'issues'}
                                        </span>
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </div>
            )}

            <AnimatePresence mode="wait" initial={false}>
                <motion.div
                    key={channel?.id ?? 'none'}
                    initial={{ opacity: 0, y: 10, scale: 0.98 }}
                    animate={{ opacity: 1, y: 0, scale: 1, transition: ease }}
                    exit={{ opacity: 0, transition: { duration: 0.1 } }}
                    data-test="preview-card"
                    className="w-[min(380px,100%)]"
                >
                    <article
                        aria-label={
                            channel ? `Preview for ${channel.name}` : 'Preview'
                        }
                        className="rounded-[26px] border border-white/10 bg-panel p-4 shadow-[0_30px_80px_rgb(0_0_0/0.5)]"
                    >
                        <header className="mb-3 flex items-center gap-3">
                            {channel ? (
                                <ChannelAvatar channel={channel} />
                            ) : (
                                <span className="size-11 rounded-full bg-linear-to-br from-[#FFB347] via-[#FF4D9D] to-[#A07DFF]" />
                            )}
                            <span className="min-w-0 flex-1">
                                <b className="block truncate text-[15px] font-semibold">
                                    {channel?.name ?? 'Your post'}
                                </b>
                                <span className="block truncate text-[13px] text-muted-foreground">
                                    {channel
                                        ? (channel.handle ??
                                          channel.platform_name)
                                        : 'Pick a channel to see how it reads there'}
                                </span>
                            </span>
                            <span className="rounded-full bg-white/10 px-2.5 py-1 text-[11.5px] font-semibold text-muted-foreground">
                                Preview
                            </span>
                        </header>

                        <Body text={text} />
                        <MediaGrid media={target?.media ?? draft.media} />

                        {counter && counter.over > 0 && (
                            <p className="mt-3 flex items-start gap-1.5 rounded-xl bg-bad/10 px-3 py-2 text-sm font-medium text-bad">
                                <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                                <span className="text-pretty">
                                    {counter.over} over {channel?.platform_name}
                                    &apos;s limit of {counter.max}. It is not
                                    cut: shorten it before it can go out.
                                </span>
                            </p>
                        )}
                    </article>

                    {draft.chain.map((part, index) => (
                        <div
                            key={part.key}
                            className="flex flex-col items-center"
                        >
                            <span
                                aria-hidden
                                className="h-4 w-0.5 bg-white/15"
                            />
                            <article
                                aria-label={`Post ${index + 2} of the thread`}
                                className={cn(
                                    'w-full rounded-[22px] border border-white/10 bg-panel p-4',
                                    !threads && 'border-warn/40 opacity-70',
                                )}
                            >
                                <p className="mb-2 font-mono text-xs text-muted-foreground">
                                    {index + 2} / {draft.chain.length + 1}
                                </p>
                                <Body text={part.text} />
                                <MediaGrid media={part.media} />
                            </article>
                        </div>
                    ))}

                    {draft.chain.length > 0 && !threads && channel && (
                        <p className="mt-3 flex items-start gap-1.5 text-sm font-medium text-warn">
                            <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                            {channel.name} cannot take a thread, so this cannot
                            go out there as it is.
                        </p>
                    )}
                </motion.div>
            </AnimatePresence>

            <p className="max-w-[380px] text-center text-xs text-pretty text-muted-foreground">
                A plain preview of what is sent. Each platform lays it out its
                own way.
            </p>
        </div>
    );
}
