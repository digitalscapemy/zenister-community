import {
    CopyPlus,
    MessageSquarePlus,
    Trash2,
    TriangleAlert,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { AfterPublishDraft } from '@/features/composer/draft';
import { ChannelAvatar } from '@/features/posts/post-bits';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { ComposerChannel } from '@/types';

type ActionKey = keyof ComposerChannel['features']['after_publish'];

type Props = {
    /** The channels picked for this post. */
    channels: ComposerChannel[];
    value: AfterPublishDraft;
    onChange: (value: AfterPublishDraft) => void;
    disabled: boolean;
    /** False for members who cannot publish: they see what is set and cannot change it. */
    allowed: boolean;
};

/** The longest a post can wait to be posted again, in hours (30 days). */
const MAX_REPOST_HOURS = 720;

const MAX_DELETE_DAYS = 365;

const field =
    'h-10 rounded-xl border border-white/10 bg-panel px-3 text-[15px] outline-none focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60';

/** "Ada on X", "Ada on X and Acme Page", "Ada on X, Acme Page and 2 more". */
function names(channels: ComposerChannel[]): string {
    const list = channels.map((channel) => channel.name);

    if (list.length <= 2) {
        return list.join(' and ');
    }

    if (list.length === 3) {
        return `${list[0]}, ${list[1]} and ${list[2]}`;
    }

    return `${list[0]}, ${list[1]} and ${list.length - 2} more`;
}

/** The platforms of some channels, each once: "TikTok and Pinterest". */
function platforms(channels: ComposerChannel[]): string {
    const list = [...new Set(channels.map((channel) => channel.platform_name))];

    return list.length <= 1
        ? (list[0] ?? '')
        : `${list.slice(0, -1).join(', ')} and ${list[list.length - 1]}`;
}

type RowProps = {
    action: ActionKey;
    icon: LucideIcon;
    title: string;
    /** One line under the title while the action is off. */
    hint: string;
    /** Why a platform is left out, as a clause: "an app cannot comment there". */
    cannot: string;
    on: boolean;
    onToggle: (on: boolean) => void;
    channels: ComposerChannel[];
    disabled: boolean;
    children: ReactNode;
};

function Row({
    action,
    icon: Icon,
    title,
    hint,
    cannot,
    on,
    onToggle,
    channels,
    disabled,
    children,
}: RowProps) {
    const gets = channels.filter(
        (channel) => channel.features.after_publish[action],
    );
    const misses = channels.filter(
        (channel) => !channel.features.after_publish[action],
    );
    // Nothing to switch on while no picked channel can do it. What is already on can always be switched off.
    const unavailable = !on && channels.length > 0 && gets.length === 0;

    return (
        <li
            data-test={`after-publish-${action}`}
            data-on={on}
            className={cn(
                'rounded-2xl border bg-panel-2',
                on ? 'border-plan' : 'border-white/10',
            )}
        >
            <button
                type="button"
                role="switch"
                aria-checked={on}
                disabled={disabled || unavailable}
                onClick={() => onToggle(!on)}
                className="grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-3 rounded-2xl px-3.5 py-3 text-left outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:cursor-not-allowed disabled:opacity-60"
            >
                <span
                    aria-hidden
                    className={cn(
                        'grid size-9 place-items-center rounded-xl',
                        on
                            ? 'bg-plan text-primary-foreground'
                            : 'bg-white/5 text-muted-foreground',
                    )}
                >
                    <Icon className="size-[18px]" />
                </span>
                <span className="min-w-0">
                    <span className="block text-base font-semibold">
                        {title}
                    </span>
                    <span className="block text-[13px] text-pretty text-muted-foreground">
                        {unavailable
                            ? `Not possible on ${platforms(misses)}: ${cannot}.`
                            : hint}
                    </span>
                </span>
                <span
                    aria-hidden
                    className={cn(
                        'relative h-6 w-11 rounded-full transition-colors',
                        on ? 'bg-plan' : 'bg-white/15',
                    )}
                >
                    <span
                        className={cn(
                            'absolute top-0.5 left-0.5 size-5 rounded-full bg-white transition-transform',
                            on && 'translate-x-5',
                        )}
                    />
                </span>
            </button>

            <AnimatePresence initial={false}>
                {on && (
                    <motion.div
                        initial={{ opacity: 0, height: 0 }}
                        animate={{
                            opacity: 1,
                            height: 'auto',
                            transition: ease,
                        }}
                        exit={{
                            opacity: 0,
                            height: 0,
                            transition: { duration: 0.12 },
                        }}
                        className="overflow-hidden"
                    >
                        <div className="grid gap-3 border-t border-white/10 px-3.5 py-3">
                            {children}

                            {channels.length === 0 ? (
                                <p className="text-[13px] text-muted-foreground">
                                    Pick a channel above to see where this will
                                    happen.
                                </p>
                            ) : (
                                <div className="grid gap-2">
                                    {gets.length > 0 && (
                                        <div
                                            data-test="after-publish-gets"
                                            className="flex flex-wrap items-center gap-2 text-[13px] text-muted-foreground"
                                        >
                                            <span>Happens on</span>
                                            {gets.map((channel) => (
                                                <span
                                                    key={channel.id}
                                                    className="inline-flex items-center gap-1.5 rounded-full border border-white/10 py-0.5 pr-2.5 pl-0.5 text-foreground"
                                                >
                                                    <ChannelAvatar
                                                        channel={channel}
                                                        size="sm"
                                                    />
                                                    <span className="max-w-40 truncate">
                                                        {channel.name}
                                                    </span>
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                    {misses.length > 0 && (
                                        <p
                                            data-test="after-publish-misses"
                                            className="flex items-start gap-1.5 text-[13px] font-medium text-pretty text-warn"
                                        >
                                            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
                                            <span>
                                                {gets.length === 0
                                                    ? 'None of the picked channels will get this'
                                                    : `Not on ${names(misses)}`}
                                                : {cannot} ({platforms(misses)}
                                                ).
                                            </span>
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                    </motion.div>
                )}
            </AnimatePresence>
        </li>
    );
}

/**
 * "After it is published": a first comment, the same post again later, and
 * taking the post down later. Each is carried out per channel once the post
 * is live there, and only on the platforms that can do it; the channels
 * that are left out are named.
 */
export function AfterPublish({
    channels,
    value,
    onChange,
    disabled,
    allowed,
}: Props) {
    const hours = value.repost_after_hours;
    const [repostUnit, setRepostUnit] = useState<'hours' | 'days'>(
        hours !== null && hours % 24 !== 0 ? 'hours' : 'days',
    );
    const per = repostUnit === 'days' ? 24 : 1;
    const remove = value.delete_after;
    const anything =
        value.first_comment !== null || hours !== null || remove !== null;

    // Members who cannot publish have nothing to set here.
    if (!allowed && !anything) {
        return null;
    }

    const locked = disabled || !allowed;

    return (
        <section
            data-test="composer-after-publish"
            className="grid gap-2.5 pt-2"
        >
            <div className="grid gap-0.5">
                <h3 className="font-display text-lg font-extrabold tracking-[-0.02em]">
                    After it is published
                </h3>
                <p className="text-[13px] text-pretty text-muted-foreground">
                    {allowed
                        ? 'Optional. Each one happens on every picked channel that can do it, once the post is live there.'
                        : 'Only editors and admins can change these.'}
                </p>
            </div>

            <ul className="grid gap-2.5">
                <Row
                    action="first_comment"
                    icon={MessageSquarePlus}
                    title="Add a first comment"
                    hint="Comments under the post as the channel itself, right after it goes out."
                    cannot="an app cannot comment there"
                    on={value.first_comment !== null}
                    onToggle={(on) =>
                        onChange({ ...value, first_comment: on ? '' : null })
                    }
                    channels={channels}
                    disabled={locked}
                >
                    <div className="grid gap-1.5">
                        <label
                            htmlFor="after-publish-comment"
                            className="text-sm font-semibold"
                        >
                            Comment
                        </label>
                        <textarea
                            id="after-publish-comment"
                            data-test="after-publish-comment"
                            rows={3}
                            maxLength={10000}
                            disabled={locked}
                            value={value.first_comment ?? ''}
                            onChange={(event) =>
                                onChange({
                                    ...value,
                                    first_comment: event.target.value,
                                })
                            }
                            placeholder="Links, hashtags or a question to start the conversation"
                            className="w-full resize-y rounded-xl border border-white/10 bg-panel px-3 py-2.5 text-[15px] leading-relaxed outline-none focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60"
                        />
                        <p className="text-[13px] text-pretty text-muted-foreground">
                            Keep it short: X allows 280 characters, Bluesky 300,
                            Threads 500. A comment that is too long for a
                            channel is not added there.
                        </p>
                    </div>
                </Row>

                <Row
                    action="repost"
                    icon={CopyPlus}
                    title="Post it again later"
                    hint="Publishes a copy of the post on the same channel after a while."
                    cannot="publishing there is not open"
                    on={hours !== null}
                    onToggle={(on) =>
                        onChange({
                            ...value,
                            repost_after_hours: on ? 24 : null,
                        })
                    }
                    channels={channels}
                    disabled={locked}
                >
                    <div className="flex flex-wrap items-center gap-2 text-[15px]">
                        <label
                            htmlFor="after-publish-repost"
                            className="font-semibold"
                        >
                            Again after
                        </label>
                        <input
                            id="after-publish-repost"
                            data-test="after-publish-repost"
                            type="number"
                            inputMode="numeric"
                            min={1}
                            max={MAX_REPOST_HOURS / per}
                            disabled={locked}
                            value={
                                hours === null ? '' : Math.round(hours / per)
                            }
                            onChange={(event) => {
                                const amount = Math.floor(
                                    Number(event.target.value),
                                );

                                onChange({
                                    ...value,
                                    repost_after_hours: Math.min(
                                        MAX_REPOST_HOURS,
                                        Math.max(1, amount || 1) * per,
                                    ),
                                });
                            }}
                            className={cn(field, 'w-24')}
                        />
                        <select
                            aria-label="Unit"
                            disabled={locked}
                            value={repostUnit}
                            onChange={(event) => {
                                const unit =
                                    event.target.value === 'hours'
                                        ? 'hours'
                                        : 'days';
                                const amount = Math.max(
                                    1,
                                    Math.round((hours ?? 24) / per),
                                );

                                setRepostUnit(unit);
                                onChange({
                                    ...value,
                                    repost_after_hours: Math.min(
                                        MAX_REPOST_HOURS,
                                        amount * (unit === 'days' ? 24 : 1),
                                    ),
                                });
                            }}
                            className={field}
                        >
                            <option value="hours">hours</option>
                            <option value="days">days</option>
                        </select>
                        <span className="text-[13px] text-muted-foreground">
                            30 days at most. The copy counts as a post of its
                            own.
                        </span>
                    </div>
                </Row>

                <Row
                    action="delete"
                    icon={Trash2}
                    title="Delete it later"
                    hint="Takes the post down from the platform. It stays in Zenister."
                    cannot="an app cannot delete posts there"
                    on={remove !== null}
                    onToggle={(on) =>
                        onChange({
                            ...value,
                            delete_after: on ? { days: 7 } : null,
                        })
                    }
                    channels={channels}
                    disabled={locked}
                >
                    <div className="flex flex-wrap items-center gap-2 text-[15px]">
                        <select
                            aria-label="When to delete"
                            data-test="after-publish-delete-mode"
                            disabled={locked}
                            value={remove && 'at' in remove ? 'at' : 'days'}
                            onChange={(event) =>
                                onChange({
                                    ...value,
                                    delete_after:
                                        event.target.value === 'at'
                                            ? { at: '' }
                                            : { days: 7 },
                                })
                            }
                            className={field}
                        >
                            <option value="days">After a number of days</option>
                            <option value="at">On a date</option>
                        </select>
                        {remove && 'at' in remove ? (
                            <input
                                aria-label="Date and time to delete"
                                data-test="after-publish-delete-at"
                                type="datetime-local"
                                disabled={locked}
                                value={remove.at.slice(0, 16)}
                                onChange={(event) =>
                                    onChange({
                                        ...value,
                                        delete_after: {
                                            at: event.target.value,
                                        },
                                    })
                                }
                                className={cn(field, '[color-scheme:dark]')}
                            />
                        ) : (
                            <>
                                <input
                                    aria-label="Days"
                                    data-test="after-publish-delete-days"
                                    type="number"
                                    inputMode="numeric"
                                    min={1}
                                    max={MAX_DELETE_DAYS}
                                    disabled={locked}
                                    value={remove?.days ?? ''}
                                    onChange={(event) =>
                                        onChange({
                                            ...value,
                                            delete_after: {
                                                days: Math.min(
                                                    MAX_DELETE_DAYS,
                                                    Math.max(
                                                        1,
                                                        Math.floor(
                                                            Number(
                                                                event.target
                                                                    .value,
                                                            ),
                                                        ) || 1,
                                                    ),
                                                ),
                                            },
                                        })
                                    }
                                    className={cn(field, 'w-24')}
                                />
                                <span>days after it went out</span>
                            </>
                        )}
                    </div>
                    {remove && 'at' in remove && (
                        <p className="text-[13px] text-pretty text-muted-foreground">
                            In the workspace's timezone. A post that goes out
                            after this date is not deleted.
                        </p>
                    )}
                </Row>
            </ul>
        </section>
    );
}
