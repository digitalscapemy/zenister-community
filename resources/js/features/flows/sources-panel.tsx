import { router, useForm } from '@inertiajs/react';
import { ExternalLink, Plus, RefreshCw, Rss, Trash2 } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import SourceController from '@/actions/App/Http/Controllers/Flows/SourceController';
import { Button } from '@/components/ui/button';
import { FieldError, ZenInput } from '@/components/zen/form';
import { Panel } from '@/components/zen/panel';
import { timeAgo } from '@/features/channels/status';
import { Segmented } from '@/features/flows/builder-fields';
import { waitLabel } from '@/features/flows/summary';
import type { FlowSource } from '@/features/flows/types';
import { ConfirmDialog } from '@/features/webhooks/confirm-dialog';
import { ease, fadeUp } from '@/lib/motion';
import { cn } from '@/lib/utils';

type Props = {
    workspace: string;
    sources: FlowSource[];
    /** How often a feed can be checked, in minutes. */
    intervals: number[];
    canManage: boolean;
    now: number;
    /** Open the add form right away (the builder sent the member here). */
    adding: boolean;
    onAdding: (adding: boolean) => void;
};

/** The feeds of the workspace: add one, see its latest items, check it now, remove it. */
export function SourcesPanel({
    workspace,
    sources,
    intervals,
    canManage,
    now,
    adding,
    onAdding,
}: Props) {
    const [busy, setBusy] = useState<string | null>(null);
    const [removing, setRemoving] = useState<FlowSource | null>(null);

    const check = (source: FlowSource) => {
        setBusy(source.id);
        router.post(
            SourceController.check({
                source: source.id,
            }).url,
            {},
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const remove = () => {
        if (!removing) {
            return;
        }

        setBusy(removing.id);
        router.delete(
            SourceController.destroy({
                source: removing.id,
            }).url,
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(null);
                    setRemoving(null);
                },
            },
        );
    };

    return (
        <motion.section
            variants={fadeUp}
            aria-labelledby="flow-feeds"
            data-test="flow-sources"
            className="grid gap-4"
        >
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2
                        id="flow-feeds"
                        className="font-display text-2xl leading-tight font-extrabold tracking-[-0.02em]"
                    >
                        Feeds
                    </h2>
                    <p className="mt-1 text-[15px] text-muted-foreground">
                        RSS and Atom feeds a flow can listen to. Only items
                        published after you add a feed set a flow off.
                    </p>
                </div>
                {canManage && !adding && (
                    <Button
                        variant="secondary"
                        data-test="source-add"
                        onClick={() => onAdding(true)}
                    >
                        <Plus /> Add a feed
                    </Button>
                )}
            </div>

            <AnimatePresence initial={false}>
                {canManage && adding && (
                    <motion.div
                        initial={{ opacity: 0, height: 0 }}
                        animate={{ opacity: 1, height: 'auto' }}
                        exit={{ opacity: 0, height: 0 }}
                        transition={ease}
                        className="overflow-hidden"
                    >
                        <AddSource
                            workspace={workspace}
                            intervals={intervals}
                            onDone={() => onAdding(false)}
                        />
                    </motion.div>
                )}
            </AnimatePresence>

            {sources.length === 0 && !adding && (
                <Panel className="flex items-center gap-4 p-6">
                    <span className="grid size-12 shrink-0 place-items-center rounded-2xl bg-white/8 text-muted-foreground">
                        <Rss className="size-6" />
                    </span>
                    <p className="text-[15px] text-muted-foreground">
                        No feeds yet. Add your blog or a news feed to turn its
                        new items into posts.
                    </p>
                </Panel>
            )}

            {sources.map((source) => (
                <Panel
                    key={source.id}
                    layout="position"
                    data-test="source"
                    data-status={source.status}
                    className={cn(
                        'grid gap-4 rounded-[22px] p-5 sm:p-6',
                        source.status === 'failing' && 'border-bad/40',
                    )}
                >
                    <div className="flex flex-wrap items-start gap-x-4 gap-y-3">
                        <div className="min-w-0 flex-1 basis-64">
                            <h3 className="font-display text-xl leading-tight font-extrabold tracking-[-0.02em]">
                                {source.title}
                            </h3>
                            <p className="mt-1 font-mono text-sm break-all text-muted-foreground">
                                {source.url}
                            </p>
                        </div>
                        {canManage && (
                            <div className="flex items-center gap-2">
                                <Button
                                    variant="secondary"
                                    data-test="source-check"
                                    disabled={busy !== null}
                                    onClick={() => check(source)}
                                >
                                    <RefreshCw
                                        className={cn(
                                            busy === source.id &&
                                                'animate-spin',
                                        )}
                                    />
                                    {busy === source.id
                                        ? 'Checking…'
                                        : 'Check now'}
                                </Button>
                                <Button
                                    variant="outline"
                                    size="icon"
                                    data-test="source-remove"
                                    aria-label={`Remove ${source.title}`}
                                    disabled={busy !== null}
                                    onClick={() => setRemoving(source)}
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                        )}
                    </div>

                    {source.status === 'failing' && source.error && (
                        <p
                            role="alert"
                            className="rounded-2xl border border-bad/30 bg-bad/10 px-4 py-3 text-[15px] font-medium text-bad"
                        >
                            {source.error} Zenister keeps trying, less often.
                        </p>
                    )}

                    <p className="text-sm text-muted-foreground">
                        Checked every {waitLabel(source.interval_minutes)}
                        {' · '}
                        {source.last_checked_at
                            ? `last checked ${timeAgo(source.last_checked_at, now)}`
                            : 'not checked yet'}
                        {' · '}
                        {source.used_by.length > 0
                            ? `used by ${source.used_by.join(', ')}`
                            : 'no flow listens to it yet'}
                    </p>

                    <div className="grid gap-2 border-t border-white/10 pt-4">
                        <p className="text-[15px] font-semibold">
                            Latest items
                        </p>
                        {source.items.length === 0 ? (
                            <p className="text-[15px] text-muted-foreground">
                                This feed has no items yet.
                            </p>
                        ) : (
                            <ul className="grid gap-1.5">
                                {source.items.map((item) => (
                                    <li
                                        key={item.id}
                                        data-test="source-item"
                                        className="flex items-center gap-3 rounded-2xl border border-white/10 bg-panel-2/60 px-3.5 py-2.5"
                                    >
                                        {item.image_url ? (
                                            <img
                                                src={item.image_url}
                                                alt=""
                                                loading="lazy"
                                                referrerPolicy="no-referrer"
                                                className="size-10 shrink-0 rounded-xl object-cover"
                                            />
                                        ) : (
                                            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-white/8 text-muted-foreground">
                                                <Rss className="size-4" />
                                            </span>
                                        )}
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-[15px] font-medium">
                                                {item.title}
                                            </span>
                                            {item.published_at && (
                                                <span className="block text-sm text-muted-foreground">
                                                    {timeAgo(
                                                        item.published_at,
                                                        now,
                                                    )}
                                                </span>
                                            )}
                                        </span>
                                        {item.url && (
                                            <a
                                                href={item.url}
                                                target="_blank"
                                                rel="noreferrer noopener"
                                                aria-label={`Open ${item.title}`}
                                                className="grid size-9 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                                            >
                                                <ExternalLink className="size-4" />
                                            </a>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </Panel>
            ))}

            <ConfirmDialog
                open={removing !== null}
                title="Remove this feed?"
                confirm="Remove feed"
                cancel="Keep feed"
                tone="danger"
                busy={busy !== null}
                onConfirm={remove}
                onClose={() => setRemoving(null)}
            >
                Zenister stops checking{' '}
                <span className="font-semibold text-foreground">
                    {removing?.title}
                </span>
                .
                {removing && removing.used_by.length > 0
                    ? ` It is used by ${removing.used_by.join(', ')}, so change or delete ${removing.used_by.length === 1 ? 'that flow' : 'those flows'} first.`
                    : ' Posts already made from it stay.'}
            </ConfirmDialog>
        </motion.section>
    );
}

function AddSource({
    workspace: _workspace,
    intervals,
    onDone,
}: {
    workspace: string;
    intervals: number[];
    onDone: () => void;
}) {
    const form = useForm({
        url: '',
        interval_minutes: intervals[0] ?? 15,
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.post(SourceController.store().url, {
            preserveScroll: true,
            onSuccess: onDone,
        });
    };

    return (
        <Panel
            // Not a `stagger` child here: it enters with its own height animation.
            variants={undefined}
            className="rounded-[22px] p-5 sm:p-6"
        >
            <form onSubmit={submit} className="grid gap-5">
                <div className="grid gap-2">
                    <label
                        htmlFor="source-url"
                        className="text-[15px] font-medium"
                    >
                        Address of the feed
                    </label>
                    <ZenInput
                        id="source-url"
                        name="url"
                        type="url"
                        inputMode="url"
                        data-test="source-url"
                        autoFocus
                        spellCheck={false}
                        autoComplete="off"
                        placeholder="https://example.com/feed.xml"
                        value={form.data.url}
                        aria-invalid={Boolean(form.errors.url)}
                        onChange={(event) =>
                            form.setData('url', event.target.value)
                        }
                        className="font-mono"
                    />
                    <p className="text-sm text-muted-foreground">
                        Must start with https://. Zenister reads it once now to
                        make sure it is a feed.
                    </p>
                    <FieldError message={form.errors.url} />
                </div>

                <div className="grid gap-2">
                    <span className="text-[15px] font-medium">
                        Check it every
                    </span>
                    <Segmented
                        label="How often to check"
                        test="source-interval"
                        value={String(form.data.interval_minutes)}
                        options={intervals.map((minutes) => ({
                            value: String(minutes),
                            label: waitLabel(minutes),
                        }))}
                        onChange={(value) =>
                            form.setData('interval_minutes', Number(value))
                        }
                    />
                </div>

                <div className="flex flex-wrap justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        data-test="source-save"
                        disabled={
                            form.processing || form.data.url.trim() === ''
                        }
                    >
                        {form.processing ? 'Reading the feed…' : 'Add feed'}
                    </Button>
                </div>
            </form>
        </Panel>
    );
}
