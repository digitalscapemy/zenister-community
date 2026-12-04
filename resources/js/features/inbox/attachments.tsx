import { ArrowUpRight, FileText, ImageOff, Music } from 'lucide-react';
import { useState } from 'react';
import { cn } from '@/lib/utils';
import type { InboxAttachment } from './types';

/**
 * What came in with a message: pictures in a small grid, a video or a
 * sound with its own player, anything else as a file to open. Files stay
 * on the platform: a picture whose address has run out turns into a link.
 */
export function Attachments({
    attachments,
    className,
}: {
    attachments: InboxAttachment[];
    className?: string;
}) {
    if (attachments.length === 0) {
        return null;
    }

    const images = attachments.filter((item) => item.type === 'image');
    const others = attachments.filter((item) => item.type !== 'image');

    return (
        <div
            data-test="inbox-attachments"
            className={cn('grid grid-cols-[minmax(0,1fr)] gap-2', className)}
        >
            {images.length > 0 && (
                <div
                    className={cn(
                        'grid gap-1.5',
                        images.length === 1
                            ? 'grid-cols-[minmax(0,1fr)]'
                            : 'grid-cols-2',
                    )}
                >
                    {images.map((image) => (
                        <Picture
                            key={image.url}
                            image={image}
                            single={images.length === 1}
                        />
                    ))}
                </div>
            )}

            {others.map((item) =>
                item.type === 'video' ? (
                    <video
                        key={item.url}
                        src={item.url}
                        poster={item.preview_url ?? undefined}
                        controls
                        playsInline
                        preload="metadata"
                        data-test="inbox-attachment-video"
                        className="max-h-72 w-full rounded-xl bg-black"
                    >
                        <FileLink attachment={item} />
                    </video>
                ) : item.type === 'audio' ? (
                    <div
                        key={item.url}
                        className="flex items-center gap-2 rounded-xl bg-black/20 p-2"
                    >
                        <Music
                            aria-hidden
                            className="size-4 shrink-0 opacity-70"
                        />
                        <audio
                            src={item.url}
                            controls
                            preload="none"
                            data-test="inbox-attachment-audio"
                            className="h-9 w-full min-w-0"
                        />
                    </div>
                ) : (
                    <FileLink key={item.url} attachment={item} />
                ),
            )}
        </div>
    );
}

function Picture({
    image,
    single,
}: {
    image: InboxAttachment;
    single: boolean;
}) {
    const [failed, setFailed] = useState(false);

    if (failed) {
        return <FileLink attachment={image} gone />;
    }

    return (
        <a
            href={image.url}
            target="_blank"
            rel="noreferrer"
            data-test="inbox-attachment-image"
            className="block overflow-hidden rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-foreground"
        >
            <img
                src={image.preview_url ?? image.url}
                alt={image.name ?? 'Picture sent with this message'}
                loading="lazy"
                referrerPolicy="no-referrer"
                onError={() => setFailed(true)}
                className={cn(
                    'w-full bg-black/20 object-cover',
                    single ? 'max-h-72' : 'aspect-square',
                )}
            />
        </a>
    );
}

function FileLink({
    attachment,
    gone = false,
}: {
    attachment: InboxAttachment;
    /** A picture that could not be loaded any more. */
    gone?: boolean;
}) {
    const Icon = gone ? ImageOff : FileText;

    return (
        <a
            href={attachment.url}
            target="_blank"
            rel="noreferrer"
            data-test="inbox-attachment-file"
            className="flex min-w-0 items-center gap-2.5 rounded-xl bg-black/20 px-3 py-2.5 text-sm outline-none hover:bg-black/30 focus-visible:ring-2 focus-visible:ring-foreground"
        >
            <Icon aria-hidden className="size-4 shrink-0 opacity-70" />
            <span className="min-w-0 flex-1 truncate">
                {gone
                    ? 'Picture (open on the platform)'
                    : (attachment.name ?? 'Attachment')}
            </span>
            <ArrowUpRight aria-hidden className="size-4 shrink-0 opacity-70" />
        </a>
    );
}
