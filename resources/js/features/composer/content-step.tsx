import {
    ArrowDown,
    ArrowUp,
    CircleAlert,
    Layers,
    Plus,
    Trash2,
    TriangleAlert,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { Button } from '@/components/ui/button';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { countersFor, newPart } from '@/features/composer/draft';
import type {
    Attachment,
    Counter,
    Draft,
    Part,
} from '@/features/composer/draft';
import { MediaTray } from '@/features/composer/media-tray';
import { ease, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { ComposerChannel, PostIssue, PostValidation } from '@/types';

type Props = {
    draft: Draft;
    onChange: (draft: Draft) => void;
    /** The picked channels, in the order the workspace lists them. */
    selected: ComposerChannel[];
    validation: PostValidation | null;
    /** Most posts in one thread, the first included. */
    maxParts: number;
    disabled: boolean;
};

/** Live length per channel: "Bluesky 212 / 300", red with words when over. */
function Counters({ counters, id }: { counters: Counter[]; id: string }) {
    if (counters.length === 0) {
        return null;
    }

    return (
        <ul
            id={id}
            aria-label="Length per channel"
            className="flex flex-wrap gap-1.5"
        >
            {counters.map(({ channel, used, max, over }) => (
                <li
                    key={channel.id}
                    data-test="counter"
                    data-over={over > 0}
                    title={channel.name}
                    className={cn(
                        'flex h-7 items-center gap-1.5 rounded-full border px-2 font-mono text-xs',
                        over > 0
                            ? 'border-bad/50 bg-bad/10 font-medium text-bad'
                            : 'border-white/10 bg-panel-2 text-muted-foreground',
                    )}
                >
                    <PlatformIcon
                        platform={channel.platform}
                        size="sm"
                        className="size-4 rounded-[5px]"
                    />
                    <span className="sr-only">{channel.name}:</span>
                    {over > 0 && <TriangleAlert className="size-3" />}
                    <span>
                        {used}
                        {max !== null && ` / ${max}`}
                    </span>
                    {over > 0 && <span>({over} over)</span>}
                </li>
            ))}
        </ul>
    );
}

function Issues({ issues }: { issues: PostIssue[] }) {
    if (issues.length === 0) {
        return null;
    }

    // The same sentence for several channels is said once.
    const messages = [...new Set(issues.map((issue) => issue.message))];

    return (
        <ul className="grid gap-1">
            {messages.map((message) => (
                <li
                    key={message}
                    className="flex items-start gap-1.5 text-sm font-medium text-bad"
                >
                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                    <span className="text-pretty">{message}</span>
                </li>
            ))}
        </ul>
    );
}

const textareaClass =
    'w-full resize-y rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-base leading-relaxed outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60 aria-invalid:border-bad';

type EditorProps = {
    /** 0 = the post itself; 1.. = follow-up parts of the thread. */
    index: number;
    total: number;
    text: string;
    media: Attachment[];
    counters: Counter[];
    issues: PostIssue[];
    disabled: boolean;
    onText: (text: string) => void;
    onMedia: (media: Attachment[]) => void;
};

/** Text, counters and media of one post. */
function Editor({
    index,
    total,
    text,
    media,
    counters,
    issues,
    disabled,
    onText,
    onMedia,
}: EditorProps) {
    const owner = total > 1 ? `Post ${index + 1} of the thread` : 'Post';
    const textIssues = issues.filter((issue) => !issue.field.includes('media'));
    const mediaIssues = issues.filter((issue) => issue.field.includes('media'));
    const over = counters.some((counter) => counter.over > 0);

    return (
        <div className="grid gap-2.5">
            <textarea
                id={`composer-text-${index}`}
                data-test={`composer-text-${index}`}
                aria-label={`${owner} text`}
                aria-describedby={`composer-counters-${index}`}
                aria-invalid={over || textIssues.length > 0}
                rows={index === 0 ? 6 : 3}
                disabled={disabled}
                value={text}
                placeholder={
                    index === 0
                        ? 'Write it once. You can adjust it per channel in the next step.'
                        : 'What comes next?'
                }
                onChange={(event) => onText(event.target.value)}
                className={textareaClass}
            />
            <Counters counters={counters} id={`composer-counters-${index}`} />
            <Issues issues={textIssues} />
            <MediaTray
                id={`composer-media-${index}`}
                owner={owner}
                media={media}
                onChange={onMedia}
                disabled={disabled}
                invalid={mediaIssues.length > 0}
            />
            <Issues issues={mediaIssues} />
        </div>
    );
}

/** Step 1: what to share. The text, its media, and the rest of the thread. */
export function ContentStep({
    draft,
    onChange,
    selected,
    validation,
    maxParts,
    disabled,
}: Props) {
    const issues = validation?.issues ?? [];
    const total = draft.chain.length + 1;
    const canAdd = total < maxParts;
    const threadChannels = selected.filter(
        (channel) => channel.features.thread,
    );
    const flatChannels = selected.filter((channel) => !channel.features.thread);

    const setPart = (key: string, change: Partial<Part>) =>
        onChange({
            ...draft,
            chain: draft.chain.map((part) =>
                part.key === key ? { ...part, ...change } : part,
            ),
        });

    const movePart = (from: number, to: number) => {
        const chain = [...draft.chain];
        const [part] = chain.splice(from, 1);

        chain.splice(to, 0, part);
        onChange({ ...draft, chain });
    };

    const names = (list: ComposerChannel[]) =>
        list.map((channel) => channel.name).join(', ');

    return (
        <div className="grid gap-5">
            <Editor
                index={0}
                total={total}
                text={draft.text}
                media={draft.media}
                counters={countersFor(
                    draft.text,
                    selected,
                    draft,
                    validation,
                    true,
                )}
                issues={issues.filter(
                    (issue) =>
                        issue.field === 'text' ||
                        issue.field === 'media' ||
                        /^media\.\d+$/.test(issue.field),
                )}
                disabled={disabled}
                onText={(text) => onChange({ ...draft, text })}
                onMedia={(media) => onChange({ ...draft, media })}
            />

            <section
                id="composer-thread"
                tabIndex={-1}
                aria-labelledby="composer-thread-title"
                className="grid gap-3 rounded-2xl outline-none focus-visible:ring-2 focus-visible:ring-foreground"
            >
                <div className="flex items-center gap-2.5">
                    <span className="grid size-8 place-items-center rounded-full bg-white/10">
                        <Layers className="size-4" />
                    </span>
                    <h3
                        id="composer-thread-title"
                        className="font-display text-xl font-extrabold tracking-[-0.02em]"
                    >
                        Thread
                    </h3>
                    {total > 1 && (
                        <span className="font-mono text-xs text-muted-foreground">
                            {total} of {maxParts} posts
                        </span>
                    )}
                </div>

                <p
                    data-test="thread-note"
                    className="text-sm text-pretty text-muted-foreground"
                >
                    {total === 1 &&
                        'Add follow-up posts that publish as replies, one after the other.'}
                    {total > 1 &&
                        selected.length === 0 &&
                        'Pick channels in the next step to see which of them can take a thread.'}
                    {total > 1 && threadChannels.length > 0 && (
                        <>
                            Goes out as a thread on{' '}
                            <span className="font-medium text-foreground">
                                {names(threadChannels)}
                            </span>
                            .{' '}
                        </>
                    )}
                    {total > 1 && flatChannels.length > 0 && (
                        <span className="font-medium text-warn">
                            {names(flatChannels)} cannot take a thread: remove
                            the extra posts or{' '}
                            {flatChannels.length === 1
                                ? 'that channel'
                                : 'those channels'}
                            .
                        </span>
                    )}
                </p>

                <Issues
                    issues={issues.filter((issue) => issue.field === 'chain')}
                />

                <ol className="grid gap-3">
                    <AnimatePresence initial={false}>
                        {draft.chain.map((part, index) => (
                            <motion.li
                                key={part.key}
                                layout
                                initial={{ opacity: 0, y: 12 }}
                                animate={{
                                    opacity: 1,
                                    y: 0,
                                    transition: spring,
                                }}
                                exit={{
                                    opacity: 0,
                                    scale: 0.97,
                                    transition: { duration: 0.14 },
                                }}
                                transition={spring}
                                data-test="thread-part"
                                className="relative grid gap-2.5 rounded-2xl border border-white/10 bg-white/[0.03] p-3"
                            >
                                <div className="flex items-center gap-1.5">
                                    <span className="grid h-7 min-w-7 place-items-center rounded-full bg-plan px-2 font-mono text-xs font-medium text-primary-foreground">
                                        {index + 2}
                                    </span>
                                    <span className="mr-auto text-sm font-semibold">
                                        Post {index + 2}
                                    </span>
                                    {!disabled && (
                                        <>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                aria-label={`Move post ${index + 2} up`}
                                                disabled={index === 0}
                                                onClick={() =>
                                                    movePart(index, index - 1)
                                                }
                                            >
                                                <ArrowUp />
                                            </Button>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                aria-label={`Move post ${index + 2} down`}
                                                disabled={
                                                    index ===
                                                    draft.chain.length - 1
                                                }
                                                onClick={() =>
                                                    movePart(index, index + 1)
                                                }
                                            >
                                                <ArrowDown />
                                            </Button>
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                data-test="thread-remove"
                                                aria-label={`Remove post ${index + 2}`}
                                                className="text-muted-foreground hover:text-bad"
                                                onClick={() =>
                                                    onChange({
                                                        ...draft,
                                                        chain: draft.chain.filter(
                                                            (item) =>
                                                                item.key !==
                                                                part.key,
                                                        ),
                                                    })
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </>
                                    )}
                                </div>
                                <Editor
                                    index={index + 1}
                                    total={total}
                                    text={part.text}
                                    media={part.media}
                                    counters={countersFor(
                                        part.text,
                                        threadChannels,
                                        draft,
                                        validation,
                                        false,
                                    )}
                                    issues={issues.filter((issue) =>
                                        issue.field.startsWith(
                                            `chain.${index}.`,
                                        ),
                                    )}
                                    disabled={disabled}
                                    onText={(text) =>
                                        setPart(part.key, { text })
                                    }
                                    onMedia={(media) =>
                                        setPart(part.key, { media })
                                    }
                                />
                            </motion.li>
                        ))}
                    </AnimatePresence>
                </ol>

                {!disabled && (
                    <motion.div layout transition={ease}>
                        <Button
                            type="button"
                            variant="secondary"
                            data-test="thread-add"
                            disabled={!canAdd}
                            onClick={() =>
                                onChange({
                                    ...draft,
                                    chain: [...draft.chain, newPart()],
                                })
                            }
                        >
                            <Plus />
                            {total === 1
                                ? 'Make it a thread'
                                : 'Add another post'}
                        </Button>
                        {!canAdd && (
                            <p className="mt-2 text-sm text-muted-foreground">
                                A thread can have at most {maxParts} posts.
                            </p>
                        )}
                    </motion.div>
                )}
            </section>
        </div>
    );
}
