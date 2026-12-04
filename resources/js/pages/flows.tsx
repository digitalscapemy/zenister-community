import { Head, Link, router, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import FlowController from '@/actions/App/Http/Controllers/Flows/FlowController';
import { Button } from '@/components/ui/button';
import { PageTitle } from '@/components/zen/page-title';
import { Panel } from '@/components/zen/panel';
import { Screen } from '@/components/zen/screen';
import { FlowBuilder } from '@/features/flows/flow-builder';
import { FlowRow } from '@/features/flows/flow-row';
import type { FlowRowAction } from '@/features/flows/flow-row';
import { RecipeGallery } from '@/features/flows/recipe-gallery';
import { RunHistory } from '@/features/flows/run-history';
import { SourcesPanel } from '@/features/flows/sources-panel';
import {
    blankDraft,
    draftFromFlow,
    draftFromRecipe,
} from '@/features/flows/summary';
import type {
    Flow,
    FlowCatalog,
    FlowChannel,
    FlowDraft,
    FlowLimit,
    FlowMember,
    FlowSource,
} from '@/features/flows/types';
import { ConfirmDialog } from '@/features/webhooks/confirm-dialog';
import { fadeUp, page, stagger } from '@/lib/motion';
import { channels as channelsRoute } from '@/routes';

type Props = {
    flows: Flow[];
    sources: FlowSource[];
    channels: FlowChannel[];
    catalog: FlowCatalog;
    /** How many flows may be on at once on the workspace's plan. */
    limit: FlowLimit;
    /** How often a feed can be checked, in minutes. */
    intervals: number[];
    timezone: string;
    /** The members a flow can act as. Empty for members who cannot manage flows. */
    members: FlowMember[];
    /** The plan picker of this workspace. */
    upgrade_url: string;
    can: { manage: boolean };
};

type View =
    | { name: 'list' }
    | { name: 'builder'; draft: FlowDraft }
    | { name: 'runs'; flowId: string; test?: boolean };

export default function Flows({
    flows,
    sources,
    channels,
    catalog,
    limit,
    intervals,
    timezone,
    members,
    upgrade_url: upgradeUrl,
    can,
}: Props) {
    const { currentTeam, auth } = usePage().props;
    const workspace = currentTeam?.slug ?? '';
    const [now] = useState(() => Date.now());
    // A notification links here with `?flow=<id>`: open that flow's runs.
    const [view, setView] = useState<View>(() => {
        const wanted =
            typeof window === 'undefined'
                ? null
                : new URLSearchParams(window.location.search).get('flow');

        return wanted && flows.some((flow) => flow.id === wanted)
            ? { name: 'runs', flowId: wanted }
            : { name: 'list' };
    });
    const [busy, setBusy] = useState<string | null>(null);
    const [deleting, setDeleting] = useState<Flow | null>(null);
    const [addingFeed, setAddingFeed] = useState(false);

    const args = (flow: Flow) => ({ flow: flow.id });
    const done = { preserveScroll: true, onFinish: () => setBusy(null) };
    const full = limit.allowed !== null && limit.used >= limit.allowed;

    const act = (action: FlowRowAction, flow: Flow) => {
        switch (action) {
            case 'edit':
                setView({ name: 'builder', draft: draftFromFlow(flow) });
                window.scrollTo({ top: 0 });
                break;
            case 'runs':
                setView({ name: 'runs', flowId: flow.id });
                window.scrollTo({ top: 0 });
                break;
            case 'test':
                setView({ name: 'runs', flowId: flow.id, test: true });
                window.scrollTo({ top: 0 });
                break;
            case 'delete':
                setDeleting(flow);
                break;
            case 'duplicate':
                setBusy(flow.id);
                router.post(FlowController.duplicate(args(flow)).url, {}, done);
                break;
            case 'toggle':
                setBusy(flow.id);
                router.post(
                    flow.status === 'active'
                        ? FlowController.disable(args(flow)).url
                        : FlowController.enable(args(flow)).url,
                    {},
                    done,
                );
                break;
        }
    };

    const confirmDelete = () => {
        if (!deleting) {
            return;
        }

        setBusy(deleting.id);
        router.delete(FlowController.destroy(args(deleting)).url, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(null);
                setDeleting(null);
            },
        });
    };

    const open = (draft: FlowDraft) => {
        setView({ name: 'builder', draft });
        window.scrollTo({ top: 0 });
    };

    const editing =
        view.name === 'builder' && view.draft.id
            ? flows.find((flow) => flow.id === view.draft.id)
            : undefined;
    const watching =
        view.name === 'runs'
            ? flows.find((flow) => flow.id === view.flowId)
            : undefined;

    const newButton = can.manage && (
        <Button
            size="lg"
            data-test="flow-new"
            onClick={() => open(blankDraft())}
            className="bg-(--c) text-[#111] hover:bg-(--c)/90"
        >
            <Plus /> New flow
        </Button>
    );

    return (
        <>
            <Head title="Flows" />
            <Screen section="flows">
                <PageTitle lead="Let it" accent="run itself">
                    {view.name === 'list' && newButton}
                </PageTitle>

                <AnimatePresence mode="wait" initial={false}>
                    {view.name === 'builder' && (
                        <motion.div
                            key={`builder-${view.draft.id ?? view.draft.recipe_key ?? 'new'}`}
                            variants={page}
                            initial="hidden"
                            animate="show"
                            exit="exit"
                        >
                            <FlowBuilder
                                workspace={workspace}
                                initial={view.draft}
                                wasActive={editing?.status === 'active'}
                                catalog={catalog}
                                sources={sources}
                                channels={channels}
                                limit={limit}
                                timezone={timezone}
                                signingSecret={editing?.signing_secret ?? null}
                                members={members}
                                actsAs={editing?.acts_as ?? null}
                                me={
                                    auth.user
                                        ? {
                                              id: auth.user.id,
                                              name: auth.user.name,
                                          }
                                        : null
                                }
                                upgradeUrl={upgradeUrl}
                                onTest={
                                    editing
                                        ? () => {
                                              setView({
                                                  name: 'runs',
                                                  flowId: editing.id,
                                                  test: true,
                                              });
                                              window.scrollTo({ top: 0 });
                                          }
                                        : null
                                }
                                onClose={() => setView({ name: 'list' })}
                                onManageFeeds={() => {
                                    setAddingFeed(true);
                                    setView({ name: 'list' });
                                }}
                            />
                        </motion.div>
                    )}

                    {view.name === 'runs' && watching && (
                        <motion.div
                            key={`runs-${watching.id}`}
                            variants={page}
                            initial="hidden"
                            animate="show"
                            exit="exit"
                        >
                            <RunHistory
                                workspace={workspace}
                                flow={watching}
                                actions={catalog.actions}
                                canManage={can.manage}
                                startWithTest={view.test === true}
                                onClose={() => setView({ name: 'list' })}
                            />
                        </motion.div>
                    )}

                    {(view.name === 'list' ||
                        (view.name === 'runs' && !watching)) && (
                        <motion.div
                            key="list"
                            variants={stagger}
                            initial="hidden"
                            animate="show"
                            exit={{
                                opacity: 0,
                                transition: { duration: 0.12 },
                            }}
                            className="flex flex-col gap-8"
                        >
                            {flows.length === 0 ? (
                                <Panel className="relative overflow-hidden p-7 sm:p-9">
                                    <span
                                        aria-hidden
                                        className="pointer-events-none absolute -top-24 -right-20 size-72 rounded-full bg-(--c)/25 blur-3xl"
                                    />
                                    <h2 className="relative font-display text-3xl leading-tight font-extrabold tracking-[-0.025em]">
                                        No flows yet
                                    </h2>
                                    <p className="relative mt-2 max-w-[60ch] text-[17px] text-muted-foreground">
                                        A flow does one repeating job for you:
                                        when something happens, and only if you
                                        say so, it does what you would have
                                        done.{' '}
                                        {can.manage
                                            ? 'Pick a recipe below, or build one from nothing.'
                                            : 'An editor or admin of this workspace can set one up.'}
                                    </p>
                                    {channels.length === 0 && currentTeam && (
                                        <p className="relative mt-4 text-[15px] text-muted-foreground">
                                            Most flows need a channel.{' '}
                                            <Link
                                                href={
                                                    channelsRoute().url
                                                }
                                                className="font-semibold text-(--c) underline-offset-4 hover:underline"
                                            >
                                                Connect one first
                                            </Link>
                                            .
                                        </p>
                                    )}
                                </Panel>
                            ) : (
                                <motion.section
                                    variants={fadeUp}
                                    aria-label="Your flows"
                                    className="grid gap-3"
                                >
                                    {flows.map((flow) => (
                                        <FlowRow
                                            key={flow.id}
                                            flow={flow}
                                            sources={sources}
                                            channels={channels}
                                            canManage={can.manage}
                                            inboxAvailable={
                                                catalog.inbox_available
                                            }
                                            inboxRefusal={catalog.inbox_refusal}
                                            upgradeUrl={
                                                (
                                                    catalog.inbox_refusal ?? ''
                                                ).includes('plan')
                                                    ? upgradeUrl
                                                    : null
                                            }
                                            now={now}
                                            busy={busy === flow.id}
                                            onAction={act}
                                        />
                                    ))}
                                    {limit.allowed !== null && (
                                        <p
                                            data-test="flow-limit"
                                            className="text-sm text-muted-foreground"
                                        >
                                            {limit.used} of {limit.allowed}{' '}
                                            {limit.allowed === 1
                                                ? 'flow'
                                                : 'flows'}{' '}
                                            on.
                                            {full &&
                                                ' Your plan runs no more at a time: switch one off to switch another on.'}
                                            {full && (
                                                <>
                                                    {' '}
                                                    <a
                                                        href={upgradeUrl}
                                                        data-test="flow-limit-see-plans"
                                                        className="font-semibold text-(--c) underline-offset-4 outline-none hover:underline focus-visible:ring-2 focus-visible:ring-foreground"
                                                    >
                                                        See plans
                                                    </a>
                                                </>
                                            )}
                                        </p>
                                    )}
                                </motion.section>
                            )}

                            {can.manage && (
                                <RecipeGallery
                                    recipes={catalog.recipes}
                                    actions={catalog.actions}
                                    onPick={(recipe) =>
                                        open(draftFromRecipe(recipe))
                                    }
                                />
                            )}

                            <SourcesPanel
                                workspace={workspace}
                                sources={sources}
                                intervals={intervals}
                                canManage={can.manage}
                                now={now}
                                adding={addingFeed}
                                onAdding={setAddingFeed}
                            />
                        </motion.div>
                    )}
                </AnimatePresence>
            </Screen>

            <ConfirmDialog
                open={deleting !== null}
                title="Delete this flow?"
                confirm="Delete flow"
                cancel="Keep flow"
                tone="danger"
                busy={busy !== null}
                onConfirm={confirmDelete}
                onClose={() => setDeleting(null)}
            >
                <span className="font-semibold text-foreground">
                    {deleting?.name}
                </span>{' '}
                stops running, and anything it was still waiting to do (post
                again, delete later) is cancelled. Posts it already made stay.
                This cannot be undone.
            </ConfirmDialog>
        </>
    );
}
