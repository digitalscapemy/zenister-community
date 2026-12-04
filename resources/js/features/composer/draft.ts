import { countText } from '@/features/posts/text';
import type {
    ComposerChannel,
    MediaItem,
    Post,
    PostAfterPublish,
    PostChannelLimits,
    PostIssue,
    PostMediaFile,
    PostMediaRef,
    PostTarget,
    PostValidation,
    SavePostInput,
} from '@/types';

/** One attached file while it is being edited. */
export type Attachment = {
    media_id: string;
    alt_text: string | null;
    /** `null` = the file is gone from the media library. */
    file: PostMediaFile | null;
};

/** A follow-up post of a thread. `key` only orders the list on screen. */
export type Part = {
    key: string;
    text: string;
    media: Attachment[];
};

/** One picked channel, with what it overrides. */
export type TargetDraft = {
    channel_id: string;
    /** This channel's own text; `null` = the post's text. */
    text: string | null;
    /** Carried through unchanged: this screen does not edit it yet. */
    media: PostMediaRef[] | null;
    /** Platform options by name (`board_id`, `privacy`). An option that is not set has no key. */
    options: Record<string, unknown>;
    /** `null` = the channel's first post type. */
    post_type: string | null;
    scheduled_at: string | null;
};

/**
 * What happens on each channel once the post is live there. `null` = that
 * action is off. A first comment that is still empty is on in the editor
 * and not sent.
 */
export type AfterPublishDraft = {
    first_comment: string | null;
    repost_after_hours: number | null;
    delete_after: { days: number } | { at: string } | null;
};

export const noAfterPublish: AfterPublishDraft = {
    first_comment: null,
    repost_after_hours: null,
    delete_after: null,
};

export type Draft = {
    text: string;
    media: Attachment[];
    chain: Part[];
    targets: TargetDraft[];
    after_publish: AfterPublishDraft;
};

export const emptyDraft: Draft = {
    text: '',
    media: [],
    chain: [],
    targets: [],
    after_publish: noAfterPublish,
};

function afterPublishFromPost(
    stored: PostAfterPublish | null,
): AfterPublishDraft {
    const remove = stored?.delete_after;

    return {
        first_comment: stored?.first_comment?.text ?? null,
        repost_after_hours: stored?.repost_after_hours ?? null,
        delete_after: remove?.at
            ? { at: remove.at }
            : remove?.days
              ? { days: remove.days }
              : null,
    };
}

/** The after-publish actions as the server stores them; `null` when none is set. */
export function afterPublishInput(
    draft: AfterPublishDraft,
): PostAfterPublish | null {
    const input: PostAfterPublish = {};

    if (draft.first_comment !== null && draft.first_comment.trim() !== '') {
        input.first_comment = { text: draft.first_comment };
    }

    if (draft.repost_after_hours !== null && draft.repost_after_hours > 0) {
        input.repost_after_hours = draft.repost_after_hours;
    }

    if (draft.delete_after !== null) {
        if ('at' in draft.delete_after) {
            if (draft.delete_after.at !== '') {
                input.delete_after = { at: draft.delete_after.at };
            }
        } else if (draft.delete_after.days > 0) {
            input.delete_after = { days: draft.delete_after.days };
        }
    }

    return Object.keys(input).length === 0 ? null : input;
}

let nextKey = 0;

export function newPart(text = '', media: Attachment[] = []): Part {
    nextKey += 1;

    return { key: `part-${nextKey}`, text, media };
}

/** Channels of a post that can still be changed (everything that has not gone out). */
export function isOpen(target: PostTarget): boolean {
    return target.status !== 'published' && target.status !== 'removed';
}

export function draftFromPost(post: Post): Draft {
    return {
        text: post.text ?? '',
        media: post.media.map(({ media_id, alt_text, file }) => ({
            media_id,
            alt_text,
            file,
        })),
        chain: post.chain.map((part) =>
            newPart(
                part.text,
                part.media.map(({ media_id, alt_text, file }) => ({
                    media_id,
                    alt_text,
                    file,
                })),
            ),
        ),
        targets: post.targets.filter(isOpen).map((target) => ({
            channel_id: target.channel_id,
            text: target.text,
            media: target.media,
            options: target.options,
            post_type: target.post_type,
            scheduled_at: target.has_time_override ? target.scheduled_at : null,
        })),
        after_publish: afterPublishFromPost(post.after_publish),
    };
}

const mediaInput = (media: { media_id: string; alt_text: string | null }[]) =>
    media.map(({ media_id, alt_text }) => ({
        media_id,
        alt_text: alt_text || null,
    }));

/** What is sent to the server for a draft. Also what "has this changed?" compares. */
export function toInput(draft: Draft): SavePostInput {
    return {
        text: draft.text,
        media: mediaInput(draft.media),
        chain: draft.chain.map((part) => ({
            text: part.text,
            media: mediaInput(part.media),
        })),
        targets: draft.targets.map((target) => ({
            channel_id: target.channel_id,
            text: target.text === '' ? null : target.text,
            ...(target.media === null
                ? {}
                : { media: mediaInput(target.media) }),
            ...(Object.keys(target.options).length === 0
                ? {}
                : { options: target.options }),
            ...(target.post_type === null
                ? {}
                : { post_type: target.post_type }),
            ...(target.scheduled_at === null
                ? {}
                : { scheduled_at: target.scheduled_at }),
        })),
        after_publish: afterPublishInput(draft.after_publish),
    };
}

/** Nothing written yet: no post is created for it. */
export function isBlank(draft: Draft): boolean {
    return (
        draft.text.trim() === '' &&
        draft.media.length === 0 &&
        draft.chain.every(
            (part) => part.text.trim() === '' && part.media.length === 0,
        )
    );
}

/** A file of the media library as a post attachment. */
export function attachmentFrom(
    media: MediaItem,
    altText?: string | null,
): Attachment {
    return {
        media_id: media.id,
        alt_text: altText ?? null,
        file: {
            id: media.id,
            kind: media.kind,
            mime_type: media.content_type,
            size_bytes: media.size_bytes,
            width: media.width,
            height: media.height,
            duration_ms: media.duration_ms,
            alt_text: media.alt_text,
            ready: media.status === 'ready',
            name: media.filename,
            url: media.url ?? '',
            thumbnail_url: media.thumbnail_url,
        },
    };
}

/** An attachment as the media picker knows files, so it opens with them picked. */
export function mediaItemFrom(attachment: Attachment): MediaItem | null {
    const file = attachment.file;

    if (!file) {
        return null;
    }

    return {
        id: file.id,
        status: file.ready ? 'ready' : 'processing',
        kind: file.kind,
        filename: file.name ?? 'File',
        content_type: file.mime_type,
        size_bytes: file.size_bytes,
        width: file.width,
        height: file.height,
        duration_ms: file.duration_ms,
        alt_text: file.alt_text,
        url: file.url,
        thumbnail_url: file.thumbnail_url,
        error: null,
        uploaded_by: null,
        can_manage: false,
        created_at: null,
        updated_at: null,
    };
}

/**
 * A channel's limits: the server's answer for the saved post when there is
 * one, else what the channel's default post type allows.
 */
export function limitsFor(
    channel: ComposerChannel,
    target: TargetDraft | undefined,
    validation: PostValidation | null,
): PostChannelLimits | null {
    const checked = validation?.channels.find(
        (item) => item.channel_id === channel.id,
    );

    if (checked?.limits) {
        return checked.limits;
    }

    const type =
        channel.post_types.find((item) => item.key === target?.post_type) ??
        channel.post_types[0];

    if (!type) {
        return null;
    }

    return {
        text_max: type.text_max,
        count_by: type.count_by,
        text_required: type.text_required,
        media_min: type.media_min,
        media_max: type.media_max,
        thread: channel.features.thread,
        thread_max_parts: channel.features.thread ? Infinity : 1,
    };
}

export type Counter = {
    channel: ComposerChannel;
    used: number;
    max: number | null;
    over: number;
};

/** How long a text is for each picked channel, tightest limit first. */
export function countersFor(
    text: string,
    channels: ComposerChannel[],
    draft: Draft,
    validation: PostValidation | null,
    /** Skip channels that write their own text (the main editor is not theirs). */
    skipOverrides: boolean,
): Counter[] {
    const counters: Counter[] = [];

    for (const channel of channels) {
        const target = draft.targets.find(
            (item) => item.channel_id === channel.id,
        );

        if (!target || (skipOverrides && target.text !== null)) {
            continue;
        }

        const limits = limitsFor(channel, target, validation);
        const used = countText(text, limits?.count_by ?? 'chars');
        const max = limits?.text_max ?? null;

        counters.push({
            channel,
            used,
            max,
            over: max === null ? 0 : Math.max(0, used - max),
        });
    }

    return counters.sort((a, b) => (a.max ?? Infinity) - (b.max ?? Infinity));
}

/** The id of the control of a platform option, so an issue can lead to it. */
export function optionFieldId(channelId: string, name: string): string {
    return `channel-option-${channelId}-${name}`;
}

/** Where an issue is fixed: which step, and the element to focus there. */
export function placeOf(
    issue: PostIssue,
    draft: Draft,
): { step: 0 | 1; id: string } {
    const field = issue.field;
    const chain = /^chain\.(\d+)\.(text|media)/.exec(field);

    if (chain) {
        const part = Number(chain[1]) + 1;

        return {
            step: 0,
            id:
                chain[2] === 'text'
                    ? `composer-text-${part}`
                    : `composer-media-${part}`,
        };
    }

    if (field === 'chain') {
        return { step: 0, id: 'composer-thread' };
    }

    if (field === 'text') {
        const own =
            issue.channel_id !== null &&
            draft.targets.some(
                (target) =>
                    target.channel_id === issue.channel_id &&
                    target.text !== null,
            );

        return own
            ? { step: 1, id: `channel-text-${issue.channel_id}` }
            : { step: 0, id: 'composer-text-0' };
    }

    if (field.startsWith('media')) {
        return { step: 0, id: 'composer-media-0' };
    }

    if (field.startsWith('options.') && issue.channel_id !== null) {
        return {
            step: 1,
            id: optionFieldId(issue.channel_id, field.slice(8)),
        };
    }

    return {
        step: 1,
        id: issue.channel_id
            ? `channel-${issue.channel_id}`
            : 'composer-channels',
    };
}

/** Issues of one channel, or of the post as a whole (`null`). */
export function issuesOf(
    validation: PostValidation | null,
    channelId: string | null,
): PostIssue[] {
    return (validation?.issues ?? []).filter(
        (issue) => issue.channel_id === channelId,
    );
}
