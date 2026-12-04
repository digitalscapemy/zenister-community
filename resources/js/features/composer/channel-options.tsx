import { ChevronDown, CircleAlert, RefreshCw, X } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { optionFieldId } from '@/features/composer/draft';
import type { TargetDraft } from '@/features/composer/draft';
import {
    errorMessage,
    isAbort,
    listChannelResources,
} from '@/features/posts/api';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type {
    ChannelResourceItem,
    ComposerChannel,
    ConnectorOptionField,
    PostIssue,
} from '@/types';

const controlClass =
    'w-full rounded-xl border border-white/10 bg-panel px-3 py-2.5 text-[15px] outline-none placeholder:text-muted-foreground/70 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:cursor-not-allowed disabled:opacity-60 aria-invalid:border-bad';

/** The option an issue is about (`options.board_id` → `board_id`), or null. */
export function optionOf(issue: PostIssue): string | null {
    return issue.field.startsWith('options.') ? issue.field.slice(8) : null;
}

/** True when an issue is shown next to one of the channel's option controls. */
export function isOptionIssue(
    issue: PostIssue,
    channel: ComposerChannel,
): boolean {
    const name = optionOf(issue);

    return (
        name !== null && channel.options.some((field) => field.name === name)
    );
}

function isSet(value: unknown): boolean {
    return (
        value !== undefined &&
        value !== null &&
        value !== '' &&
        !(Array.isArray(value) && value.length === 0)
    );
}

type FieldProps = {
    id: string;
    field: ConnectorOptionField;
    value: unknown;
    invalid: boolean;
    disabled: boolean;
    onChange: (value: unknown) => void;
};

/** Two buttons, so "not chosen yet" stays visible. Picking the chosen one again clears it. */
function YesNo({ id, field, value, invalid, disabled, onChange }: FieldProps) {
    return (
        <div
            id={id}
            tabIndex={-1}
            role="radiogroup"
            aria-label={field.label}
            aria-invalid={invalid}
            className={cn(
                'inline-flex w-fit gap-1 rounded-full border border-white/10 bg-panel p-1 outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                invalid && 'border-bad',
            )}
        >
            {[true, false].map((choice) => {
                const chosen = value === choice;

                return (
                    <button
                        key={String(choice)}
                        type="button"
                        role="radio"
                        aria-checked={chosen}
                        disabled={disabled}
                        data-test={`option-${field.name}-${choice ? 'yes' : 'no'}`}
                        onClick={() =>
                            onChange(
                                chosen && !field.required ? undefined : choice,
                            )
                        }
                        className={cn(
                            'min-w-14 rounded-full px-3.5 py-1.5 text-sm font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:cursor-not-allowed disabled:opacity-60',
                            chosen
                                ? 'bg-foreground text-background'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {choice ? 'Yes' : 'No'}
                    </button>
                );
            })}
        </div>
    );
}

/** A list of short strings: Enter or a comma adds one, Backspace on an empty box removes the last. */
function Tags({ id, field, value, invalid, disabled, onChange }: FieldProps) {
    const [typed, setTyped] = useState('');
    const tags = Array.isArray(value)
        ? value.filter((item): item is string => typeof item === 'string')
        : [];

    const add = () => {
        const tag = typed.trim().replace(/^#/, '');

        if (tag !== '' && !tags.includes(tag)) {
            onChange([...tags, tag]);
        }

        setTyped('');
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            add();
        } else if (
            event.key === 'Backspace' &&
            typed === '' &&
            tags.length > 0
        ) {
            onChange(tags.slice(0, -1));
        }
    };

    return (
        <div
            aria-invalid={invalid}
            className={cn(
                controlClass,
                'flex flex-wrap items-center gap-1.5 py-2 focus-within:border-foreground focus-within:ring-2 focus-within:ring-foreground/80',
                disabled && 'opacity-60',
            )}
        >
            {tags.map((tag) => (
                <span
                    key={tag}
                    className="inline-flex items-center gap-1 rounded-full bg-white/10 py-0.5 pr-1 pl-2.5 text-sm font-medium"
                >
                    {tag}
                    <button
                        type="button"
                        disabled={disabled}
                        aria-label={`Remove ${tag}`}
                        onClick={() =>
                            onChange(tags.filter((item) => item !== tag))
                        }
                        className="grid size-5 place-items-center rounded-full text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        <X className="size-3.5" />
                    </button>
                </span>
            ))}
            <input
                id={id}
                data-test={`option-${field.name}`}
                value={typed}
                disabled={disabled}
                onChange={(event) => setTyped(event.target.value)}
                onKeyDown={onKeyDown}
                onBlur={add}
                placeholder={tags.length === 0 ? 'Type and press Enter' : ''}
                className="min-w-32 flex-1 bg-transparent py-0.5 outline-none placeholder:text-muted-foreground/70"
            />
        </div>
    );
}

type Listing =
    | { status: 'loading' }
    | { status: 'ready'; items: ChannelResourceItem[] }
    | { status: 'error'; message: string };

/** One item of a list the platform keeps (a board, a category), loaded when the control appears. */
function Resource({
    id,
    field,
    value,
    invalid,
    disabled,
    onChange,
    workspace,
    channelId,
    dependency,
}: FieldProps & {
    workspace: string;
    channelId: string;
    /** The value of the option this one depends on; `undefined` = it depends on none. */
    dependency: string | null | undefined;
}) {
    const [attempt, setAttempt] = useState(0);
    const [loaded, setLoaded] = useState<{ key: string; listing: Listing }>({
        key: '',
        listing: { status: 'loading' },
    });
    const kind = field.resource ?? '';
    const waiting = dependency === null;
    const key = `${channelId}:${kind}:${dependency ?? ''}:${attempt}`;
    const listing: Listing =
        loaded.key === key ? loaded.listing : { status: 'loading' };

    useEffect(() => {
        if (waiting || kind === '') {
            return;
        }

        const controller = new AbortController();

        listChannelResources(
            workspace,
            channelId,
            kind,
            dependency && field.depends_on
                ? { [field.depends_on]: dependency }
                : {},
            controller.signal,
        )
            .then((items) =>
                setLoaded({ key, listing: { status: 'ready', items } }),
            )
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setLoaded({
                        key,
                        listing: {
                            status: 'error',
                            message: errorMessage(error),
                        },
                    });
                }
            });

        return () => controller.abort();
    }, [
        workspace,
        channelId,
        kind,
        dependency,
        field.depends_on,
        waiting,
        key,
    ]);

    if (waiting) {
        return (
            <select id={id} disabled className={controlClass}>
                <option>Pick the option above first</option>
            </select>
        );
    }

    if (listing.status === 'error') {
        return (
            <div
                id={id}
                tabIndex={-1}
                className="flex flex-wrap items-center gap-2 rounded-xl border border-bad/40 px-3 py-2 text-sm font-medium text-bad outline-none"
            >
                <CircleAlert className="size-4 shrink-0" />
                <span className="min-w-0 flex-1 text-pretty">
                    {listing.message}
                </span>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    onClick={() => setAttempt((count) => count + 1)}
                >
                    <RefreshCw />
                    Try again
                </Button>
            </div>
        );
    }

    const items = listing.status === 'ready' ? listing.items : [];
    const current = typeof value === 'string' ? value : '';
    const known = items.some((item) => item.id === current);

    return (
        <div className="relative">
            <select
                id={id}
                data-test={`option-${field.name}`}
                value={current}
                disabled={disabled || listing.status === 'loading'}
                aria-invalid={invalid}
                aria-busy={listing.status === 'loading'}
                onChange={(event) => onChange(event.target.value)}
                className={cn(controlClass, 'appearance-none pr-10')}
            >
                <option value="">
                    {listing.status === 'loading'
                        ? 'Loading…'
                        : items.length === 0
                          ? 'Nothing to pick from'
                          : field.required
                            ? 'Pick one'
                            : 'None'}
                </option>
                {current !== '' && !known && (
                    <option value={current}>
                        {listing.status === 'loading'
                            ? 'Loading…'
                            : 'No longer available'}
                    </option>
                )}
                {items.map((item) => (
                    <option key={item.id} value={item.id}>
                        {item.name}
                    </option>
                ))}
            </select>
            <span className="pointer-events-none absolute inset-y-0 right-3 grid place-items-center text-muted-foreground">
                {listing.status === 'loading' ? (
                    <Spinner className="size-4" />
                ) : (
                    <ChevronDown className="size-4" />
                )}
            </span>
        </div>
    );
}

function Control(
    props: FieldProps & {
        workspace: string;
        channelId: string;
        dependency: string | null | undefined;
    },
) {
    const { id, field, value, invalid, disabled, onChange } = props;
    const text = typeof value === 'string' ? value : '';
    const shared = {
        id,
        disabled,
        'aria-invalid': invalid,
        'data-test': `option-${field.name}`,
    };

    switch (field.type) {
        case 'boolean':
            return <YesNo {...props} />;
        case 'tags':
            return <Tags {...props} />;
        case 'resource':
            return <Resource {...props} />;
        case 'select':
            return (
                <div className="relative">
                    <select
                        {...shared}
                        value={text}
                        onChange={(event) => onChange(event.target.value)}
                        className={cn(controlClass, 'appearance-none pr-10')}
                    >
                        <option value="">
                            {field.required ? 'Pick one' : 'Default'}
                        </option>
                        {field.choices.map((choice) => (
                            <option key={choice.value} value={choice.value}>
                                {choice.label}
                            </option>
                        ))}
                    </select>
                    <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                </div>
            );
        case 'textarea':
            return (
                <textarea
                    {...shared}
                    rows={3}
                    value={text}
                    maxLength={field.max ?? undefined}
                    onChange={(event) => onChange(event.target.value)}
                    className={cn(controlClass, 'resize-y leading-relaxed')}
                />
            );
        case 'number':
            return (
                <input
                    {...shared}
                    type="number"
                    min={0}
                    inputMode="numeric"
                    value={typeof value === 'number' ? value : ''}
                    onChange={(event) =>
                        onChange(
                            event.target.value === '' ||
                                Number.isNaN(event.target.valueAsNumber)
                                ? undefined
                                : event.target.valueAsNumber,
                        )
                    }
                    className={cn(controlClass, 'max-w-40')}
                />
            );
        case 'datetime':
            return (
                <input
                    {...shared}
                    type="datetime-local"
                    value={text}
                    onChange={(event) => onChange(event.target.value)}
                    className={cn(controlClass, 'max-w-64 [color-scheme:dark]')}
                />
            );
        default:
            return (
                <input
                    {...shared}
                    type={field.type === 'url' ? 'url' : 'text'}
                    inputMode={field.type === 'url' ? 'url' : undefined}
                    placeholder={field.type === 'url' ? 'https://' : undefined}
                    value={text}
                    maxLength={field.max ?? undefined}
                    onChange={(event) => onChange(event.target.value)}
                    className={controlClass}
                />
            );
    }
}

const TIKTOK_MUSIC =
    'https://www.tiktok.com/legal/page/global/music-usage-confirmation/en';
const TIKTOK_BRANDED = 'https://www.tiktok.com/legal/page/global/bc-policy/en';

const legalLink =
    'font-semibold text-foreground underline underline-offset-2 hover:no-underline';

/** TikTok's content sharing guidelines ask for this line next to every post it receives. */
function TikTokConsent({ branded }: { branded: boolean }) {
    return (
        <p
            data-test="tiktok-consent"
            className="text-[13px] text-pretty text-muted-foreground"
        >
            By posting, you agree to TikTok's{' '}
            {branded && (
                <>
                    <a
                        href={TIKTOK_BRANDED}
                        target="_blank"
                        rel="noreferrer"
                        className={legalLink}
                    >
                        Branded Content Policy
                    </a>{' '}
                    and{' '}
                </>
            )}
            <a
                href={TIKTOK_MUSIC}
                target="_blank"
                rel="noreferrer"
                className={legalLink}
            >
                Music Usage Confirmation
            </a>
            .
        </p>
    );
}

type Props = {
    workspace: string;
    channel: ComposerChannel;
    target: TargetDraft;
    /** The channel's issues; the ones about an option are shown at its control. */
    issues: PostIssue[];
    disabled: boolean;
    onChange: (change: Partial<TargetDraft>) => void;
};

/**
 * What a platform asks per post: the kind of post, and its options (a
 * Pinterest board, who can see a video). What must be answered is always
 * shown; the rest opens on request.
 */
export function ChannelOptions({
    workspace,
    channel,
    target,
    issues,
    disabled,
    onChange,
}: Props) {
    const required = channel.options.filter((field) => field.required);
    const optional = channel.options.filter((field) => !field.required);
    const troubled = (field: ConnectorOptionField) =>
        issues.filter((issue) => optionOf(issue) === field.name);
    const used = optional.filter(
        (field) =>
            isSet(target.options[field.name]) || troubled(field).length > 0,
    ).length;
    const tiktok = channel.platform === 'tiktok';
    // TikTok wants its interaction and disclosure switches in plain sight.
    const [opened, setOpened] = useState(tiktok);
    const open = opened || used > 0;
    const type = target.post_type ?? channel.post_types[0]?.key ?? null;

    if (channel.post_types.length < 2 && channel.options.length === 0) {
        return null;
    }

    const setOption = (name: string, value: unknown) => {
        const next = { ...target.options };

        if (isSet(value)) {
            next[name] = value;
        } else {
            delete next[name];
        }

        // What hangs on this option no longer fits (the sections of another board).
        for (const field of channel.options) {
            if (field.depends_on === name) {
                delete next[field.name];
            }
        }

        onChange({ options: next });
    };

    const row = (field: ConnectorOptionField): ReactNode => {
        const id = optionFieldId(channel.id, field.name);
        const problems = troubled(field);
        const parent = field.depends_on
            ? target.options[field.depends_on]
            : undefined;

        return (
            <div key={field.name} className="grid gap-1.5">
                <label htmlFor={id} className="text-sm font-semibold">
                    {field.label}
                    {field.required && (
                        <span className="ml-1.5 font-medium text-muted-foreground">
                            Required
                        </span>
                    )}
                </label>
                <Control
                    id={id}
                    field={field}
                    value={target.options[field.name]}
                    invalid={problems.some(
                        (issue) => issue.severity === 'error',
                    )}
                    disabled={disabled}
                    onChange={(value) => setOption(field.name, value)}
                    workspace={workspace}
                    channelId={channel.id}
                    dependency={
                        field.depends_on === null
                            ? undefined
                            : typeof parent === 'string' && parent !== ''
                              ? parent
                              : null
                    }
                />
                {field.help && (
                    <p className="text-[13px] text-pretty text-muted-foreground">
                        {field.help}
                    </p>
                )}
                {problems.map((issue) => (
                    <p
                        key={issue.code}
                        role="alert"
                        className={cn(
                            'flex items-start gap-1.5 text-sm font-medium',
                            issue.severity === 'error'
                                ? 'text-bad'
                                : 'text-warn',
                        )}
                    >
                        <CircleAlert className="mt-0.5 size-4 shrink-0" />
                        <span className="text-pretty">{issue.message}</span>
                    </p>
                ))}
            </div>
        );
    };

    return (
        <div data-test="channel-options" className="grid gap-3.5">
            {channel.post_types.length > 1 && (
                <div className="grid gap-1.5">
                    <span className="text-sm font-semibold">Post as</span>
                    <div
                        role="radiogroup"
                        aria-label={`Kind of post for ${channel.name}`}
                        className="inline-flex w-fit flex-wrap gap-1 rounded-full border border-white/10 bg-panel p-1"
                    >
                        {channel.post_types.map((item) => (
                            <button
                                key={item.key}
                                type="button"
                                role="radio"
                                aria-checked={type === item.key}
                                disabled={disabled}
                                data-test={`post-type-${item.key}`}
                                onClick={() =>
                                    onChange({ post_type: item.key })
                                }
                                className={cn(
                                    'rounded-full px-3.5 py-1.5 text-sm font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground disabled:cursor-not-allowed disabled:opacity-60',
                                    type === item.key
                                        ? 'bg-foreground text-background'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {item.label}
                            </button>
                        ))}
                    </div>
                </div>
            )}

            {required.map(row)}

            {optional.length > 0 && (
                <div className="grid gap-3.5">
                    <button
                        type="button"
                        aria-expanded={open}
                        data-test="channel-more-options"
                        onClick={() => setOpened(!open)}
                        disabled={used > 0}
                        className="inline-flex w-fit items-center gap-1.5 rounded-sm text-sm font-semibold text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground disabled:cursor-default disabled:hover:text-muted-foreground"
                    >
                        <ChevronDown
                            className={cn(
                                'size-4 transition-transform',
                                open && 'rotate-180',
                            )}
                        />
                        {required.length > 0 ? 'More options' : 'Options'}
                        {used > 0 && ` · ${used} set`}
                    </button>
                    <AnimatePresence initial={false}>
                        {open && (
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
                                {/* Padding keeps focus rings inside the clipped box. */}
                                <div className="grid gap-3.5 p-0.5">
                                    {optional.map(row)}
                                </div>
                            </motion.div>
                        )}
                    </AnimatePresence>
                </div>
            )}

            {tiktok && (
                <TikTokConsent
                    branded={target.options.brand_content === true}
                />
            )}
        </div>
    );
}
