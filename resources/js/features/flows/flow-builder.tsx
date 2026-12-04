import { router } from '@inertiajs/react';
import { ArrowLeft, FlaskConical, Plus } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useMemo, useState } from 'react';
import type { FormEvent } from 'react';
import FlowController from '@/actions/App/Http/Controllers/Flows/FlowController';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { FieldError, ZenInput } from '@/components/zen/form';
import { Panel } from '@/components/zen/panel';
import { ActionFields } from '@/features/flows/action-fields';
import { StepCard } from '@/features/flows/builder-fields';
import type { Errors } from '@/features/flows/builder-fields';
import {
    AddCondition,
    ConditionFields,
} from '@/features/flows/condition-fields';
import {
    blankAction,
    blankCondition,
    blankTrigger,
    flowSummary,
} from '@/features/flows/summary';
import { TriggerFields } from '@/features/flows/trigger-fields';
import type {
    FlowCatalog,
    FlowChannel,
    FlowDraft,
    FlowLimit,
    FlowMember,
    FlowSource,
    TriggerKind,
} from '@/features/flows/types';
import { ease, fadeUp, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';

type Props = {
    workspace: string;
    initial: FlowDraft;
    /** Whether the flow being edited is on right now. */
    wasActive: boolean;
    catalog: FlowCatalog;
    sources: FlowSource[];
    channels: FlowChannel[];
    limit: FlowLimit;
    timezone: string;
    signingSecret: string | null;
    /** The members the flow can act as. */
    members: FlowMember[];
    /** Who the saved flow acts as right now; null for a flow that is not saved yet. */
    actsAs: { id: number; name: string; stand_in: boolean } | null;
    /** The signed-in member: who a new flow acts as unless told otherwise. */
    me: { id: number; name: string } | null;
    /** Where the plan is changed. */
    upgradeUrl: string | null;
    onClose: () => void;
    onManageFeeds: () => void;
    /** Open the runs of the saved flow and start a test there. */
    onTest: (() => void) | null;
};

/**
 * The flow builder: a form in three blocks. When (one trigger), Only if
 * (conditions, all must hold), Then (actions, in order). No canvas.
 */
export function FlowBuilder({
    workspace,
    initial,
    wasActive,
    catalog,
    sources,
    channels,
    limit,
    timezone,
    signingSecret,
    members,
    actsAs,
    me,
    upgradeUrl,
    onClose,
    onManageFeeds,
    onTest,
}: Props) {
    const [draft, setDraft] = useState<FlowDraft>(initial);
    const [errors, setErrors] = useState<Errors>({});
    const [saving, setSaving] = useState(false);

    const trigger = catalog.triggers.find(
        (item) => item.type === draft.trigger.type,
    );
    const variables = trigger?.variables ?? [];
    const conditionOptions = catalog.conditions.filter((item) =>
        item.triggers.includes(draft.trigger.type),
    );
    const actionOptions = catalog.actions.filter((item) =>
        item.triggers.includes(draft.trigger.type),
    );

    const needsInbox =
        (trigger?.needs_inbox ?? false) ||
        draft.actions.some(
            (action) =>
                catalog.actions.find((item) => item.type === action.type)
                    ?.needs_inbox,
        );
    const blockedByInbox = needsInbox && !catalog.inbox_available;
    const inboxByPlan =
        blockedByInbox && (catalog.inbox_refusal ?? '').includes('plan');
    // Who it acts as when nothing is picked: as it is for a saved flow, the member saving a new one.
    const actor =
        members.find((member) => member.id === draft.acts_as) ?? actsAs ?? me;
    const dirty = JSON.stringify(draft) !== JSON.stringify(initial);
    const full =
        !wasActive && limit.allowed !== null && limit.used >= limit.allowed;
    const canEnable = !blockedByInbox && !full;

    const summary = useMemo(
        () => flowSummary(draft, { sources, channels }),
        [draft, sources, channels],
    );

    const chooseTrigger = (type: TriggerKind) => {
        if (type === draft.trigger.type) {
            return;
        }

        // What does not fit the new trigger is dropped, not silently kept.
        setDraft({
            ...draft,
            trigger: blankTrigger(type),
            conditions: draft.conditions.filter((condition) =>
                catalog.conditions
                    .find((item) => item.type === condition.type)
                    ?.triggers.includes(type),
            ),
            actions: draft.actions.filter((action) =>
                catalog.actions
                    .find((item) => item.type === action.type)
                    ?.triggers.includes(type),
            ),
        });
        setErrors({});
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setSaving(true);

        const payload = {
            name: draft.name,
            recipe_key: draft.recipe_key,
            trigger: draft.trigger,
            conditions: draft.conditions,
            actions: draft.actions.map((action) => ({
                ...action,
                delay_minutes: Number.isFinite(action.delay_minutes)
                    ? action.delay_minutes
                    : 0,
            })),
            enabled: draft.enabled && canEnable,
            // Left out = stays as it is (a new flow acts as whoever saves it).
            ...(draft.acts_as === null ? {} : { acts_as: draft.acts_as }),
        };

        const options = {
            preserveScroll: true,
            onSuccess: onClose,
            onError: (failed: Record<string, string>) => {
                setErrors(failed);
                window.scrollTo({ top: 0, behavior: 'smooth' });
            },
            onFinish: () => setSaving(false),
        };

        if (draft.id) {
            router.put(
                FlowController.update({
                    flow: draft.id,
                }).url,
                payload,
                options,
            );
        } else {
            router.post(
                FlowController.store().url,
                payload,
                options,
            );
        }
    };

    const problems = Object.keys(errors).length;

    return (
        <motion.form
            variants={stagger}
            initial="hidden"
            animate="show"
            onSubmit={submit}
            data-test="flow-builder"
            className="flex flex-col gap-6"
        >
            <motion.div variants={fadeUp}>
                <button
                    type="button"
                    data-test="flow-builder-back"
                    onClick={onClose}
                    className="inline-flex items-center gap-2 rounded-full text-[15px] font-semibold text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    <ArrowLeft className="size-4" /> All flows
                </button>
            </motion.div>

            <Panel className="grid gap-3 rounded-[24px] p-5 sm:p-7">
                <label
                    htmlFor="flow-name"
                    className="text-[15px] font-medium text-muted-foreground"
                >
                    Name
                </label>
                <ZenInput
                    id="flow-name"
                    data-test="flow-name"
                    value={draft.name}
                    maxLength={120}
                    placeholder="What this flow does, in a few words"
                    aria-invalid={Boolean(errors.name)}
                    onChange={(event) =>
                        setDraft({ ...draft, name: event.target.value })
                    }
                    className="h-14 font-display text-xl font-bold md:text-xl"
                />
                <FieldError message={errors.name} />
                <p
                    data-test="flow-summary"
                    className="text-[15px] text-muted-foreground"
                >
                    {summary}
                </p>
            </Panel>

            <AnimatePresence>
                {problems > 0 && (
                    <motion.p
                        role="alert"
                        initial={{ opacity: 0, y: -6 }}
                        animate={{ opacity: 1, y: 0 }}
                        exit={{ opacity: 0 }}
                        transition={ease}
                        className="rounded-2xl border border-bad/30 bg-bad/10 px-4 py-3 text-[15px] font-medium text-bad"
                    >
                        {errors.actions ??
                            errors['trigger.type'] ??
                            errors.conditions ??
                            errors.acts_as ??
                            'Not saved yet. Fix what is marked below and save again.'}
                    </motion.p>
                )}
            </AnimatePresence>

            <StepCard
                step="When"
                title="What sets it off"
                hint="One thing. The flow runs once every time it happens."
                test="flow-step-when"
            >
                <div className="grid gap-2 sm:grid-cols-2">
                    {catalog.triggers.map((item) => {
                        const chosen = item.type === draft.trigger.type;

                        return (
                            <button
                                key={item.type}
                                type="button"
                                role="radio"
                                aria-checked={chosen}
                                data-test="flow-trigger"
                                data-type={item.type}
                                onClick={() => chooseTrigger(item.type)}
                                className={cn(
                                    'grid gap-1 rounded-2xl border px-4 py-3.5 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    chosen
                                        ? 'border-(--c) bg-(--c)/12'
                                        : 'border-white/10 bg-panel-2 hover:border-white/25',
                                )}
                            >
                                <span className="flex flex-wrap items-center gap-2 text-[17px] font-semibold">
                                    {item.label}
                                    {!item.available && <NeedsInbox />}
                                </span>
                                <span className="text-sm text-muted-foreground">
                                    {item.description}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <TriggerFields
                    trigger={draft.trigger}
                    sources={sources}
                    channels={channels}
                    errors={errors}
                    onChange={(next) => setDraft({ ...draft, trigger: next })}
                    onManageFeeds={onManageFeeds}
                />
            </StepCard>

            <StepCard
                step="Only if"
                title="Conditions"
                hint={
                    draft.conditions.length === 0
                        ? 'Optional. Without any, the flow runs every time.'
                        : 'All of them must hold, or the run is skipped.'
                }
                test="flow-step-if"
            >
                <AnimatePresence initial={false}>
                    {draft.conditions.map((condition, index) => (
                        <motion.div
                            // Rows have no ID of their own; their place is their identity.
                            key={`${index}-${condition.type}`}
                            initial={{ opacity: 0, height: 0 }}
                            animate={{ opacity: 1, height: 'auto' }}
                            exit={{ opacity: 0, height: 0 }}
                            transition={ease}
                            className="overflow-hidden"
                        >
                            <ConditionFields
                                index={index}
                                condition={condition}
                                definition={catalog.conditions.find(
                                    (item) => item.type === condition.type,
                                )}
                                channels={channels}
                                timezone={timezone}
                                errors={errors}
                                onChange={(next) =>
                                    setDraft({
                                        ...draft,
                                        conditions: draft.conditions.map(
                                            (item, position) =>
                                                position === index
                                                    ? next
                                                    : item,
                                        ),
                                    })
                                }
                                onRemove={() =>
                                    setDraft({
                                        ...draft,
                                        conditions: draft.conditions.filter(
                                            (_, position) => position !== index,
                                        ),
                                    })
                                }
                            />
                        </motion.div>
                    ))}
                </AnimatePresence>

                <AddCondition
                    options={conditionOptions}
                    onAdd={(definition) =>
                        setDraft({
                            ...draft,
                            conditions: [
                                ...draft.conditions,
                                blankCondition(
                                    definition.type,
                                    definition.operators[0],
                                ),
                            ],
                        })
                    }
                />
            </StepCard>

            <StepCard
                step="Then"
                title="What it does"
                hint="One or more actions, from top to bottom. If one fails, the run stops there."
                test="flow-step-then"
            >
                <AnimatePresence initial={false}>
                    {draft.actions.map((action, index) => (
                        <motion.div
                            key={`${index}-${action.type}`}
                            initial={{ opacity: 0, height: 0 }}
                            animate={{ opacity: 1, height: 'auto' }}
                            exit={{ opacity: 0, height: 0 }}
                            transition={ease}
                            className="overflow-hidden"
                        >
                            <ActionFields
                                index={index}
                                total={draft.actions.length}
                                action={action}
                                definition={catalog.actions.find(
                                    (item) => item.type === action.type,
                                )}
                                channels={channels}
                                variables={variables}
                                signingSecret={signingSecret}
                                errors={errors}
                                onChange={(next) =>
                                    setDraft({
                                        ...draft,
                                        actions: draft.actions.map(
                                            (item, position) =>
                                                position === index
                                                    ? next
                                                    : item,
                                        ),
                                    })
                                }
                                onMove={(by) => {
                                    const actions = [...draft.actions];
                                    const [moved] = actions.splice(index, 1);

                                    actions.splice(index + by, 0, moved);
                                    setDraft({ ...draft, actions });
                                    // Errors are named by position, which just changed.
                                    setErrors({});
                                }}
                                onRemove={() => {
                                    setDraft({
                                        ...draft,
                                        actions: draft.actions.filter(
                                            (_, position) => position !== index,
                                        ),
                                    });
                                    setErrors({});
                                }}
                            />
                        </motion.div>
                    ))}
                </AnimatePresence>

                <div className="grid gap-2">
                    <p className="text-[15px] font-medium">
                        {draft.actions.length === 0
                            ? 'Choose the first action'
                            : 'Add another action'}
                    </p>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {actionOptions.map((item) => (
                            <button
                                key={item.type}
                                type="button"
                                data-test="flow-action-add"
                                data-type={item.type}
                                onClick={() =>
                                    setDraft({
                                        ...draft,
                                        actions: [
                                            ...draft.actions,
                                            blankAction(item.type),
                                        ],
                                    })
                                }
                                className="flex items-start gap-3 rounded-2xl border border-dashed border-white/15 px-4 py-3 text-left transition-colors outline-none hover:border-(--c) hover:bg-(--c)/8 focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                <Plus className="mt-1 size-4 shrink-0 text-(--c)" />
                                <span className="grid gap-0.5">
                                    <span className="flex flex-wrap items-center gap-2 text-[16px] font-semibold">
                                        {item.label}
                                        {!item.available && <NeedsInbox />}
                                    </span>
                                    <span className="text-sm text-muted-foreground">
                                        {item.description}
                                    </span>
                                </span>
                            </button>
                        ))}
                    </div>
                </div>
            </StepCard>

            <StepCard
                step="As"
                title="Who it acts as"
                hint="Posts it writes belong to this member, and it can do what this member may do. If they leave the workspace, the owner takes over."
                test="flow-step-as"
            >
                <div className="grid gap-2 sm:max-w-md">
                    {members.length > 1 ? (
                        <Select
                            value={actor ? String(actor.id) : undefined}
                            onValueChange={(value) =>
                                setDraft({ ...draft, acts_as: Number(value) })
                            }
                        >
                            <SelectTrigger
                                data-test="flow-acts-as-select"
                                aria-label="The member this flow acts as"
                                aria-invalid={Boolean(errors.acts_as)}
                                className="h-12 w-full rounded-2xl border-white/10 bg-panel-2 px-4 text-base"
                            >
                                <SelectValue placeholder="Choose a member" />
                            </SelectTrigger>
                            <SelectContent className="rounded-2xl border-white/10">
                                {/* A stand-in that is not in the list any more still shows as the current value. */}
                                {actor &&
                                    !members.some(
                                        (member) => member.id === actor.id,
                                    ) && (
                                        <SelectItem value={String(actor.id)}>
                                            {actor.name}
                                        </SelectItem>
                                    )}
                                {members.map((member) => (
                                    <SelectItem
                                        key={member.id}
                                        value={String(member.id)}
                                        className="rounded-xl py-2.5 text-[15px]"
                                    >
                                        {member.name}
                                        {member.id === me?.id && ' (you)'}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    ) : (
                        <p
                            data-test="flow-acts-as"
                            className="text-[17px] font-semibold"
                        >
                            Acts as {actor?.name ?? 'you'}
                        </p>
                    )}
                    <FieldError message={errors.acts_as} />
                    {actsAs?.stand_in && draft.acts_as === null && (
                        <p className="text-sm font-medium text-pretty text-warn">
                            The member this flow acted as left the workspace or
                            may no longer manage flows, so {actsAs.name} stands
                            in. Pick someone to make it theirs.
                        </p>
                    )}
                    {members.length > 1 && (
                        <p className="text-sm text-pretty text-muted-foreground">
                            Only members who may manage flows can be picked.
                        </p>
                    )}
                </div>
            </StepCard>

            <Panel className="sticky bottom-4 z-10 flex flex-wrap items-center gap-x-5 gap-y-3 rounded-[24px] border-white/15 p-4 shadow-2xl shadow-black/40 sm:p-5">
                <button
                    type="button"
                    role="switch"
                    aria-checked={draft.enabled && canEnable}
                    disabled={!canEnable}
                    data-test="flow-enabled"
                    onClick={() =>
                        setDraft({ ...draft, enabled: !draft.enabled })
                    }
                    className="flex items-center gap-3 rounded-full text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-60"
                >
                    <span
                        aria-hidden
                        className={cn(
                            'flex h-8 w-14 shrink-0 items-center rounded-full p-1 transition-colors',
                            draft.enabled && canEnable
                                ? 'justify-end bg-(--c)'
                                : 'justify-start bg-white/15',
                        )}
                    >
                        <motion.span
                            layout
                            transition={{
                                type: 'spring',
                                stiffness: 500,
                                damping: 34,
                            }}
                            className="size-6 rounded-full bg-white"
                        />
                    </span>
                    <span className="grid">
                        <span className="text-[15px] font-semibold">
                            {draft.enabled && canEnable
                                ? 'On after saving'
                                : 'Saved switched off'}
                        </span>
                        <span className="text-sm text-muted-foreground">
                            {blockedByInbox
                                ? (catalog.inbox_refusal ??
                                  'Needs the Inbox, which is not available yet.')
                                : full
                                  ? `Your plan runs ${limit.allowed} ${limit.allowed === 1 ? 'flow' : 'flows'} at a time, and ${limit.used} ${limit.used === 1 ? 'is' : 'are'} on.`
                                  : 'You can switch it on and off from the list any time.'}
                        </span>
                    </span>
                </button>
                {(full || inboxByPlan) && upgradeUrl && (
                    <a
                        href={upgradeUrl}
                        data-test="flow-see-plans"
                        className="rounded-sm text-[15px] font-semibold text-(--c) underline-offset-4 outline-none hover:underline focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        See plans
                    </a>
                )}

                <div className="ml-auto flex flex-wrap items-center gap-2">
                    {onTest && (
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            data-test="flow-test-run"
                            disabled={dirty || saving}
                            title={
                                dirty
                                    ? 'Save your changes first: a test runs the saved flow'
                                    : 'Run it once now, without sending anything'
                            }
                            onClick={onTest}
                        >
                            <FlaskConical /> Test run
                        </Button>
                    )}
                    <Button
                        type="button"
                        variant="secondary"
                        size="lg"
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="submit"
                        size="lg"
                        data-test="flow-save"
                        disabled={saving}
                        className="bg-(--c) text-[#111] hover:bg-(--c)/90"
                    >
                        {saving ? 'Saving…' : 'Save flow'}
                    </Button>
                </div>
            </Panel>
        </motion.form>
    );
}

function NeedsInbox() {
    return (
        <span className="rounded-full border border-warn/40 px-2 py-0.5 text-[11px] font-semibold tracking-wide text-warn uppercase">
            Needs Inbox
        </span>
    );
}
