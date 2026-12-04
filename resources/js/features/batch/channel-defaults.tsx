import { CircleAlert, SlidersHorizontal } from 'lucide-react';
import { motion } from 'motion/react';
import { useMemo, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { ChannelOptions } from '@/features/composer/channel-options';
import type { TargetDraft } from '@/features/composer/draft';
import { fadeUp, stagger } from '@/lib/motion';
import type { Batch, BatchRow, ComposerChannel } from '@/types';

/** What every row of a batch uses for one channel's platform options. */
export type ChannelDefault = {
    /** `null` = the channel's usual kind of post. */
    post_type: string | null;
    /** Platform options by name (`board_id`, `privacy`). */
    options: Record<string, unknown>;
};

/** By channel ID. A channel without an entry has no defaults. */
export type ChannelDefaults = Record<string, ChannelDefault>;

/** The defaults kept on a batch (`batch.channel_options`). */
export function channelDefaultsOf(batch: Batch): ChannelDefaults {
    const kept = (batch as Batch & { channel_options?: ChannelDefaults | [] })
        .channel_options;

    // An empty set arrives as an empty list.
    return kept && !Array.isArray(kept) ? kept : {};
}

/** Whether a channel asks for anything per post: a kind of post to pick, or options. */
const asksForSomething = (channel: ComposerChannel) =>
    channel.post_types.length > 1 || channel.options.length > 0;

/**
 * The channels the batch posts to that ask for something per post: its
 * default channels and every channel a row names.
 */
function channelsInUse(
    channels: ComposerChannel[],
    batch: Batch,
    rows: BatchRow[],
): ComposerChannel[] {
    const used = new Set(batch.default_channel_ids);

    for (const row of rows) {
        for (const id of row.channel_ids) {
            used.add(id);
        }
    }

    return channels.filter(
        (channel) => used.has(channel.id) && asksForSomething(channel),
    );
}

/** What the rows still miss on a channel's options, each sentence once. */
function optionProblems(rows: BatchRow[], channelId: string): string[] {
    const found = new Set<string>();

    for (const row of rows) {
        if (row.status === 'scheduled' || row.status === 'queued') {
            continue;
        }

        for (const issue of row.issues) {
            if (
                issue.channel_id === channelId &&
                issue.severity === 'error' &&
                issue.code.startsWith('option')
            ) {
                found.add(issue.message);
            }
        }
    }

    return [...found];
}

type Props = {
    workspace: string;
    batch: Batch;
    rows: BatchRow[];
    channels: ComposerChannel[];
    disabled: boolean;
    saving: boolean;
    /** Save the whole set. Resolves to whether it was saved. */
    onSave: (defaults: ChannelDefaults) => Promise<boolean>;
};

/**
 * "Platform options": the defaults for this import. One panel per channel
 * with the same controls the composer has (a Pinterest board, a YouTube
 * title and visibility, who can see a TikTok), used by every row that goes
 * to that channel. A row's own title, link and kind of post still win.
 */
export function ChannelDefaultsButton({
    workspace,
    batch,
    rows,
    channels,
    disabled,
    saving,
    onSave,
}: Props) {
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState<ChannelDefaults>({});
    const inUse = useMemo(
        () => channelsInUse(channels, batch, rows),
        [channels, batch, rows],
    );
    const waiting = useMemo(
        () =>
            inUse.filter(
                (channel) => optionProblems(rows, channel.id).length > 0,
            ).length,
        [inUse, rows],
    );

    if (inUse.length === 0) {
        return null;
    }

    const show = () => {
        setDraft(structuredClone(channelDefaultsOf(batch)));
        setOpen(true);
    };

    const change = (channel: ComposerChannel, next: Partial<TargetDraft>) => {
        const current = draft[channel.id] ?? { post_type: null, options: {} };

        setDraft({
            ...draft,
            [channel.id]: {
                post_type:
                    next.post_type === undefined
                        ? current.post_type
                        : next.post_type,
                options: next.options ?? current.options,
            },
        });
    };

    const save = async () => {
        if (await onSave(draft)) {
            setOpen(false);
        }
    };

    return (
        <>
            <Button
                type="button"
                variant="secondary"
                data-test="batch-channel-defaults"
                onClick={show}
                className="h-11 rounded-full"
            >
                <SlidersHorizontal />
                Platform options
                {waiting > 0 && (
                    <span
                        data-test="batch-channel-defaults-waiting"
                        className="grid h-5 min-w-5 place-items-center rounded-full bg-warn px-1.5 text-xs font-bold text-[#111]"
                        aria-label={`${waiting} ${waiting === 1 ? 'channel needs' : 'channels need'} an answer`}
                    >
                        {waiting}
                    </span>
                )}
            </Button>

            <Dialog
                open={open}
                onOpenChange={(next) => !saving && setOpen(next)}
            >
                <DialogContent
                    data-test="batch-channel-defaults-dialog"
                    className="max-h-[90vh] overflow-y-auto sm:max-w-2xl"
                >
                    <DialogHeader>
                        <DialogTitle>
                            Platform options for this batch
                        </DialogTitle>
                        <DialogDescription>
                            What each channel asks for besides the caption.
                            Every row that goes to the channel uses what you set
                            here; a title, link or kind of post written in a row
                            wins over it.
                        </DialogDescription>
                    </DialogHeader>

                    <motion.ul
                        variants={stagger}
                        initial="hidden"
                        animate="show"
                        className="grid grid-cols-[minmax(0,1fr)] gap-3"
                    >
                        {inUse.map((channel) => {
                            const entry = draft[channel.id] ?? {
                                post_type: null,
                                options: {},
                            };
                            const problems = optionProblems(rows, channel.id);

                            return (
                                <motion.li
                                    key={channel.id}
                                    variants={fadeUp}
                                    data-test="batch-channel-default"
                                    data-channel={channel.id}
                                    className="grid grid-cols-[minmax(0,1fr)] gap-3.5 rounded-2xl border border-white/10 bg-panel-2 p-4"
                                >
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <PlatformIcon
                                            platform={channel.platform}
                                            size="sm"
                                        />
                                        <span className="min-w-0 truncate text-base font-semibold">
                                            {channel.name}
                                        </span>
                                        <span className="shrink-0 text-sm text-muted-foreground">
                                            {channel.platform_name}
                                        </span>
                                    </div>

                                    {problems.length > 0 && (
                                        <ul className="grid gap-1">
                                            {problems.map((problem) => (
                                                <li
                                                    key={problem}
                                                    className="flex items-start gap-1.5 text-sm font-medium text-warn"
                                                >
                                                    <CircleAlert className="mt-0.5 size-4 shrink-0" />
                                                    <span className="text-pretty">
                                                        Rows are waiting:{' '}
                                                        {problem}
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    )}

                                    <ChannelOptions
                                        workspace={workspace}
                                        channel={channel}
                                        target={{
                                            channel_id: channel.id,
                                            text: null,
                                            media: null,
                                            options: entry.options,
                                            post_type: entry.post_type,
                                            scheduled_at: null,
                                        }}
                                        issues={[]}
                                        disabled={disabled || saving}
                                        onChange={(next) =>
                                            change(channel, next)
                                        }
                                    />
                                </motion.li>
                            );
                        })}
                    </motion.ul>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            disabled={saving}
                            onClick={() => setOpen(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            data-test="batch-channel-defaults-save"
                            disabled={disabled || saving}
                            onClick={() => void save()}
                        >
                            {saving && <Spinner />}
                            Save and check rows
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
