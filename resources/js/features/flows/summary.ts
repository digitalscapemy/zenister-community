import { platformName } from '@/components/zen/platform-icon';
import type {
    ActionKind,
    ConditionKind,
    Flow,
    FlowAction,
    FlowChannel,
    FlowCondition,
    FlowDraft,
    FlowRecipe,
    FlowSource,
    FlowTrigger,
    RunStatus,
    TriggerKind,
} from '@/features/flows/types';

export type Tone = 'ok' | 'warn' | 'bad' | 'muted';

export const toneText: Record<Tone, string> = {
    ok: 'text-ok',
    warn: 'text-warn',
    bad: 'text-bad',
    muted: 'text-muted-foreground',
};

export const toneDot: Record<Tone, string> = {
    ok: 'bg-ok',
    warn: 'bg-warn',
    bad: 'bg-bad',
    muted: 'bg-muted-foreground',
};

export const WEEKDAYS = [
    { value: 1, label: 'Mon' },
    { value: 2, label: 'Tue' },
    { value: 3, label: 'Wed' },
    { value: 4, label: 'Thu' },
    { value: 5, label: 'Fri' },
    { value: 6, label: 'Sat' },
    { value: 7, label: 'Sun' },
];

export const OPERATOR_LABELS: Record<string, string> = {
    in: 'is one of',
    not_in: 'is not one of',
    contains: 'contains',
    not_contains: 'does not contain',
    equals: 'is exactly',
    starts_with: 'starts with',
    is: 'is',
    within: 'is within',
};

export const ITEM_FIELDS = [
    { value: 'title', label: 'Title' },
    { value: 'summary', label: 'Summary' },
    { value: 'author', label: 'Author' },
    { value: 'link', label: 'Link' },
];

export const RUN_LABELS: Record<RunStatus, { label: string; tone: Tone }> = {
    running: { label: 'Running', tone: 'warn' },
    succeeded: { label: 'Succeeded', tone: 'ok' },
    failed: { label: 'Failed', tone: 'bad' },
    skipped: { label: 'Skipped', tone: 'muted' },
};

type Names = { sources: FlowSource[]; channels: FlowChannel[] };

function channelList(ids: string[] | undefined, channels: FlowChannel[]) {
    // Two channels of one brand often share a name: say which platform.
    const shared = (name: string) =>
        channels.filter((channel) => channel.name === name).length > 1;
    const names = (ids ?? [])
        .map((id) => channels.find((channel) => channel.id === id))
        .filter((channel): channel is FlowChannel => Boolean(channel))
        .map((channel) =>
            shared(channel.name)
                ? `${channel.name} (${platformName(channel.platform)})`
                : channel.name,
        );

    if (names.length === 0) {
        return null;
    }

    return names.length <= 2 ? names.join(' and ') : `${names.length} channels`;
}

/** "a new item appears in Acme blog". */
export function triggerSentence(trigger: FlowTrigger, names: Names): string {
    const where = channelList(trigger.config.channel_ids, names.channels);

    switch (trigger.type) {
        case 'source_item_found': {
            const source = names.sources.find(
                (item) => item.id === trigger.config.source_id,
            );

            return source
                ? `a new item appears in ${source.title}`
                : 'a new item appears in a feed';
        }

        case 'post_published':
            return `a post is published on ${where ?? 'any channel'}`;
        case 'post_failed':
            return `a post fails on ${where ?? 'any channel'}`;
        case 'message_keyword_matched': {
            const kinds = trigger.config.kinds ?? ['comment', 'dm'];
            const what =
                kinds.length === 2
                    ? 'a comment or message'
                    : kinds[0] === 'dm'
                      ? 'a message'
                      : 'a comment';
            const keywords = (trigger.config.keywords ?? [])
                .slice(0, 3)
                .map((keyword) => `"${keyword}"`)
                .join(trigger.config.match === 'all' ? ' and ' : ' or ');

            return `${what} on ${where ?? 'any channel'} says ${keywords || 'a keyword'}`;
        }
    }
}

export function waitLabel(minutes: number): string {
    if (minutes % 1440 === 0) {
        return `${minutes / 1440} ${minutes === 1440 ? 'day' : 'days'}`;
    }

    if (minutes % 60 === 0) {
        return `${minutes / 60} ${minutes === 60 ? 'hour' : 'hours'}`;
    }

    return `${minutes} ${minutes === 1 ? 'minute' : 'minutes'}`;
}

/** "add it to the queue of Ada on X". */
export function actionSentence(action: FlowAction, names: Names): string {
    const config = action.config;
    const wait =
        action.delay_minutes > 0
            ? `wait ${waitLabel(action.delay_minutes)}, then `
            : '';

    const what = (() => {
        switch (action.type) {
            case 'create_post': {
                const where =
                    channelList(config.channel_ids, names.channels) ??
                    'your channels';

                if (config.mode === 'queue') {
                    return `add a post to the queue of ${where}`;
                }

                if (config.mode === 'offset') {
                    return `schedule a post on ${where} ${waitLabel(config.offset_minutes ?? 1)} later`;
                }

                return `write a draft for ${where}`;
            }

            case 'add_first_comment':
                return 'add a first comment';
            case 'repost_after':
                return `post it again after ${waitLabel((config.hours ?? 1) * 60)}`;
            case 'delete_after':
                return config.at
                    ? 'delete it on a date'
                    : `delete it after ${waitLabel((config.hours ?? 1) * 60)}`;
            case 'send_webhook':
                return 'call a webhook';
            case 'notify':
                return config.audience === 'everyone'
                    ? 'notify everyone'
                    : config.audience === 'admins'
                      ? 'notify the admins'
                      : 'notify me';
            case 'reply_comment':
                return 'reply to the comment';
            case 'send_dm':
                return 'send a direct message';
        }
    })();

    return wait + what;
}

/** One sentence for a flow: "When a post fails on any channel, notify me." */
export function flowSummary(
    flow: Pick<Flow, 'trigger' | 'conditions' | 'actions'>,
    names: Names,
): string {
    const actions = flow.actions.map((action) => actionSentence(action, names));
    const only =
        flow.conditions.length > 0
            ? ` and ${flow.conditions.length === 1 ? 'one condition holds' : `${flow.conditions.length} conditions hold`}`
            : '';

    return `When ${triggerSentence(flow.trigger, names)}${only}, ${actions.join(', then ') || 'do nothing yet'}.`;
}

export function flowState(flow: Flow): {
    label: string;
    tone: Tone;
    detail: string | null;
} {
    if (flow.status === 'active') {
        return { label: 'On', tone: 'ok', detail: null };
    }

    if (flow.status === 'errored') {
        return {
            label: 'Paused by Zenister',
            tone: 'bad',
            detail:
                flow.paused_reason ??
                'This flow kept failing, so it was paused.',
        };
    }

    return { label: 'Off', tone: 'muted', detail: flow.paused_reason };
}

// --- Building blocks of the builder -----------------------------------------

export function blankTrigger(type: TriggerKind): FlowTrigger {
    switch (type) {
        case 'source_item_found':
            return { type, config: { source_id: null } };
        case 'message_keyword_matched':
            return {
                type,
                config: {
                    channel_ids: [],
                    kinds: ['comment', 'dm'],
                    keywords: [],
                    match: 'any',
                },
            };
        default:
            return { type, config: { channel_ids: [] } };
    }
}

export function blankAction(type: ActionKind): FlowAction {
    const config = ((): FlowAction['config'] => {
        switch (type) {
            case 'create_post':
                return {
                    mode: 'draft',
                    channel_ids: [],
                    text_template: '{{item.title}}\n\n{{item.link}}',
                    include_image: true,
                };
            case 'repost_after':
                return { hours: 24 };
            case 'delete_after':
                return { hours: 24 };
            case 'send_webhook':
                return { url: '' };
            case 'notify':
                return {
                    audience: 'creator',
                    channels: ['in_app', 'email'],
                    message: '',
                };
            default:
                return { text: '' };
        }
    })();

    return { type, delay_minutes: 0, config };
}

export function blankCondition(
    type: ConditionKind,
    operator: string,
): FlowCondition {
    switch (type) {
        case 'channel':
        case 'platform':
            return { type, operator, value: [] };
        case 'has_image':
            return { type, operator, value: true };
        case 'time':
            return {
                type,
                operator,
                value: { days: [1, 2, 3, 4, 5], from: '09:00', to: '17:00' },
            };
        case 'item_field':
            return { type, operator, value: '', field: 'title' };
        default:
            return { type, operator, value: '' };
    }
}

export function blankDraft(): FlowDraft {
    return {
        id: null,
        name: '',
        recipe_key: null,
        enabled: true,
        acts_as: null,
        trigger: blankTrigger('post_published'),
        conditions: [],
        actions: [],
    };
}

export function draftFromRecipe(recipe: FlowRecipe): FlowDraft {
    return {
        id: null,
        name: recipe.name,
        recipe_key: recipe.key,
        enabled: recipe.available,
        acts_as: null,
        // Copies, so editing the draft never changes the recipe on the page.
        trigger: structuredClone(recipe.trigger),
        conditions: structuredClone(recipe.conditions),
        actions: structuredClone(recipe.actions),
    };
}

export function draftFromFlow(flow: Flow): FlowDraft {
    return {
        id: flow.id,
        name: flow.name,
        recipe_key: flow.recipe_key,
        enabled: flow.status === 'active',
        // A stand-in is not a choice: saving leaves who it acts as alone.
        acts_as:
            flow.acts_as && !flow.acts_as.stand_in ? flow.acts_as.id : null,
        trigger: structuredClone(flow.trigger),
        conditions: structuredClone(flow.conditions),
        actions: structuredClone(flow.actions),
    };
}
