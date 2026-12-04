import { ArrowDown, ArrowUp, Clock, Trash2 } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { ZenInput } from '@/components/zen/form';
import {
    ChannelPicker,
    FieldBlock,
    MultiPills,
    NumberField,
    Segmented,
    TemplateField,
} from '@/features/flows/builder-fields';
import type { Errors } from '@/features/flows/builder-fields';
import { waitLabel } from '@/features/flows/summary';
import type {
    CatalogAction,
    FlowAction,
    FlowChannel,
} from '@/features/flows/types';
import { ease } from '@/lib/motion';

type Props = {
    index: number;
    total: number;
    action: FlowAction;
    definition: CatalogAction | undefined;
    channels: FlowChannel[];
    variables: { name: string; description: string }[];
    /** The flow's signing secret, once it has been saved. */
    signingSecret: string | null;
    errors: Errors;
    onChange: (action: FlowAction) => void;
    onMove: (by: -1 | 1) => void;
    onRemove: () => void;
};

const WAIT_UNITS = [
    { value: 'minutes', label: 'Minutes', minutes: 1 },
    { value: 'hours', label: 'Hours', minutes: 60 },
    { value: 'days', label: 'Days', minutes: 1440 },
] as const;

/** One "Then" card: what the action is, its settings, and its place in the order. */
export function ActionFields({
    index,
    total,
    action,
    definition,
    channels,
    variables,
    signingSecret,
    errors,
    onChange,
    onMove,
    onRemove,
}: Props) {
    const key = `actions.${index}`;
    const config = action.config;
    const error = (field: string) => errors[`${key}.config.${field}`];
    const set = (patch: Partial<FlowAction['config']>) =>
        onChange({ ...action, config: { ...config, ...patch } });

    return (
        <div
            data-test="flow-action"
            data-type={action.type}
            className="grid gap-4 rounded-2xl border border-white/10 bg-panel-2/60 p-4 sm:p-5"
        >
            <div className="flex flex-wrap items-start gap-x-3 gap-y-2">
                <span className="grid size-9 shrink-0 place-items-center rounded-full bg-white/10 font-display text-[15px] font-extrabold">
                    {index + 1}
                </span>
                <div className="min-w-0 flex-1 basis-56">
                    <h3 className="text-lg leading-tight font-semibold">
                        {definition?.label ?? action.type}
                    </h3>
                    <p className="text-[15px] text-muted-foreground">
                        {definition?.description}
                    </p>
                </div>
                <div className="flex items-center gap-1">
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Move this action up"
                        disabled={index === 0}
                        onClick={() => onMove(-1)}
                    >
                        <ArrowUp />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Move this action down"
                        disabled={index === total - 1}
                        onClick={() => onMove(1)}
                    >
                        <ArrowDown />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Remove this action"
                        data-test="flow-action-remove"
                        onClick={onRemove}
                    >
                        <Trash2 />
                    </Button>
                </div>
            </div>

            {definition && !definition.available && (
                <p
                    role="status"
                    className="rounded-2xl border border-warn/30 bg-warn/10 px-4 py-3 text-[15px] font-medium text-warn"
                >
                    Needs the Inbox, which is not available yet. You can save
                    the flow now; it stays off until the Inbox is here.
                </p>
            )}

            {errors[`${key}.type`] && (
                <p role="alert" className="text-sm font-medium text-bad">
                    {errors[`${key}.type`]}
                </p>
            )}

            {action.type === 'create_post' && (
                <>
                    <FieldBlock label="What happens to the post">
                        <Segmented
                            label="What happens to the post"
                            test="flow-post-mode"
                            value={config.mode ?? 'draft'}
                            options={[
                                { value: 'draft', label: 'Save as draft' },
                                { value: 'queue', label: 'Add to queue' },
                                { value: 'offset', label: 'Schedule later' },
                            ]}
                            onChange={(mode) =>
                                set({
                                    mode,
                                    offset_minutes:
                                        mode === 'offset'
                                            ? (config.offset_minutes ?? 30)
                                            : undefined,
                                })
                            }
                        />
                        <p className="text-sm text-muted-foreground">
                            {config.mode === 'queue'
                                ? 'It takes the next free queue slot of each channel, and counts against your monthly posts.'
                                : config.mode === 'offset'
                                  ? 'It is scheduled that long after the flow runs, and counts against your monthly posts.'
                                  : 'It waits on Plan for someone to schedule it.'}
                        </p>
                    </FieldBlock>

                    {config.mode === 'offset' && (
                        <FieldBlock
                            label="How much later"
                            htmlFor={`${key}-offset`}
                            error={error('offset_minutes')}
                        >
                            <NumberField
                                id={`${key}-offset`}
                                value={config.offset_minutes ?? 30}
                                min={1}
                                max={43200}
                                unit="minutes after the flow runs"
                                invalid={Boolean(error('offset_minutes'))}
                                onChange={(offset_minutes) =>
                                    set({ offset_minutes })
                                }
                            />
                        </FieldBlock>
                    )}

                    <FieldBlock label="Post to" error={error('channel_ids')}>
                        <ChannelPicker
                            test="flow-post-channels"
                            channels={channels}
                            values={config.channel_ids ?? []}
                            onChange={(channel_ids) => set({ channel_ids })}
                        />
                    </FieldBlock>

                    <FieldBlock
                        label="What the post says"
                        htmlFor={`${key}-template`}
                        error={error('text_template')}
                    >
                        <TemplateField
                            id={`${key}-template`}
                            test="flow-post-template"
                            value={config.text_template ?? ''}
                            variables={variables}
                            invalid={Boolean(error('text_template'))}
                            onChange={(text_template) => set({ text_template })}
                        />
                    </FieldBlock>

                    <MultiPills
                        label="Image"
                        values={config.include_image ? ['image'] : []}
                        options={[
                            {
                                value: 'image',
                                label: "Attach the item's image when it has one",
                            },
                        ]}
                        onChange={(values) =>
                            set({ include_image: values.length > 0 })
                        }
                    />
                </>
            )}

            {(action.type === 'add_first_comment' ||
                action.type === 'reply_comment' ||
                action.type === 'send_dm') && (
                <FieldBlock
                    label={
                        action.type === 'add_first_comment'
                            ? 'The comment'
                            : action.type === 'reply_comment'
                              ? 'The reply'
                              : 'The message'
                    }
                    htmlFor={`${key}-text`}
                    error={error('text')}
                    hint={
                        action.type === 'add_first_comment'
                            ? 'Works on the platforms where Zenister can comment. On the others the run says so.'
                            : 'One person gets at most one automatic answer from this flow per day.'
                    }
                >
                    <TemplateField
                        id={`${key}-text`}
                        test="flow-action-text"
                        rows={3}
                        value={config.text ?? ''}
                        variables={variables}
                        invalid={Boolean(error('text'))}
                        onChange={(text) => set({ text })}
                    />
                </FieldBlock>
            )}

            {action.type === 'repost_after' && (
                <FieldBlock
                    label="Post it again after"
                    htmlFor={`${key}-hours`}
                    error={error('hours')}
                    hint="A copy goes out on the same channel and counts against your monthly posts. The copy is not posted again."
                >
                    <NumberField
                        id={`${key}-hours`}
                        test="flow-action-hours"
                        value={config.hours ?? 24}
                        min={1}
                        max={168}
                        unit="hours after it was published"
                        invalid={Boolean(error('hours'))}
                        onChange={(hours) => set({ hours })}
                    />
                </FieldBlock>
            )}

            {action.type === 'delete_after' && (
                <>
                    <FieldBlock label="Delete it">
                        <Segmented
                            label="When to delete"
                            value={config.at === undefined ? 'hours' : 'at'}
                            options={[
                                { value: 'hours', label: 'After some hours' },
                                { value: 'at', label: 'On a date' },
                            ]}
                            onChange={(mode) =>
                                onChange({
                                    ...action,
                                    config:
                                        mode === 'at'
                                            ? { at: '' }
                                            : { hours: 24 },
                                })
                            }
                        />
                    </FieldBlock>

                    {config.at === undefined ? (
                        <FieldBlock
                            label="After"
                            htmlFor={`${key}-hours`}
                            error={error('hours')}
                            hint="The post is taken down from the platform. It stays in Zenister, marked as removed."
                        >
                            <NumberField
                                id={`${key}-hours`}
                                test="flow-action-hours"
                                value={config.hours ?? 24}
                                min={1}
                                max={8760}
                                unit="hours after it was published"
                                invalid={Boolean(error('hours'))}
                                onChange={(hours) => set({ hours })}
                            />
                        </FieldBlock>
                    ) : (
                        <FieldBlock
                            label="On"
                            htmlFor={`${key}-at`}
                            error={error('at')}
                            hint="In your own time. Posts published after this moment are deleted right away."
                        >
                            <ZenInput
                                id={`${key}-at`}
                                type="datetime-local"
                                value={localInput(config.at)}
                                aria-invalid={Boolean(error('at'))}
                                onChange={(event) =>
                                    set({
                                        at:
                                            event.target.value === ''
                                                ? ''
                                                : new Date(
                                                      event.target.value,
                                                  ).toISOString(),
                                    })
                                }
                                className="sm:w-72"
                            />
                        </FieldBlock>
                    )}
                </>
            )}

            {action.type === 'send_webhook' && (
                <>
                    <FieldBlock
                        label="Address"
                        htmlFor={`${key}-url`}
                        error={error('url')}
                        hint="Must start with https:// and be reachable from the internet. Zenister sends a POST with what set the flow off."
                    >
                        <ZenInput
                            id={`${key}-url`}
                            data-test="flow-action-url"
                            type="url"
                            inputMode="url"
                            spellCheck={false}
                            autoComplete="off"
                            placeholder="https://example.com/hooks/zenister"
                            value={config.url ?? ''}
                            aria-invalid={Boolean(error('url'))}
                            onChange={(event) =>
                                set({ url: event.target.value })
                            }
                            className="font-mono"
                        />
                    </FieldBlock>
                    <SigningSecret secret={signingSecret} />
                </>
            )}

            {action.type === 'notify' && (
                <>
                    <FieldBlock label="Who">
                        <Segmented
                            label="Who is notified"
                            test="flow-notify-audience"
                            value={config.audience ?? 'creator'}
                            options={[
                                { value: 'creator', label: 'Me' },
                                { value: 'admins', label: 'Owners and admins' },
                                { value: 'everyone', label: 'Everyone' },
                            ]}
                            onChange={(audience) => set({ audience })}
                        />
                    </FieldBlock>
                    <FieldBlock label="How" error={error('channels')}>
                        <MultiPills
                            label="How they are notified"
                            values={config.channels ?? []}
                            options={[
                                { value: 'in_app', label: 'In the app' },
                                { value: 'email', label: 'By email' },
                            ]}
                            onChange={(channels) => set({ channels })}
                        />
                    </FieldBlock>
                    <FieldBlock
                        label="Message"
                        htmlFor={`${key}-message`}
                        error={error('message')}
                    >
                        <TemplateField
                            id={`${key}-message`}
                            test="flow-action-message"
                            rows={3}
                            value={config.message ?? ''}
                            variables={variables}
                            invalid={Boolean(error('message'))}
                            onChange={(message) => set({ message })}
                        />
                    </FieldBlock>
                </>
            )}

            <WaitFirst
                minutes={action.delay_minutes}
                error={errors[`${key}.delay_minutes`]}
                onChange={(delay_minutes) =>
                    onChange({ ...action, delay_minutes })
                }
            />
        </div>
    );
}

/** An ISO instant as the value of a `datetime-local` input, in the browser's own time. */
function localInput(iso: string | undefined): string {
    if (!iso) {
        return '';
    }

    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** "Wait first": off by default, a number and a unit when on. */
function WaitFirst({
    minutes,
    error,
    onChange,
}: {
    minutes: number;
    error?: string;
    onChange: (minutes: number) => void;
}) {
    const initial =
        minutes > 0 && minutes % 1440 === 0
            ? 'days'
            : minutes > 0 && minutes % 60 === 0
              ? 'hours'
              : 'minutes';
    const [unit, setUnit] =
        useState<(typeof WAIT_UNITS)[number]['value']>(initial);
    const per = WAIT_UNITS.find((item) => item.value === unit)?.minutes ?? 1;
    const on = minutes > 0 || Number.isNaN(minutes);

    return (
        <div className="grid gap-3 border-t border-white/10 pt-4">
            <button
                type="button"
                role="switch"
                aria-checked={on}
                data-test="flow-action-wait"
                onClick={() => onChange(on ? 0 : 10)}
                className="flex items-center gap-2.5 self-start rounded-full text-[15px] font-semibold text-muted-foreground outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
            >
                <Clock className="size-4" />
                {on && Number.isFinite(minutes)
                    ? `Waits ${waitLabel(minutes)} first`
                    : 'Wait first'}
                <span className="font-normal">{on ? '· Remove' : '· Off'}</span>
            </button>
            <AnimatePresence initial={false}>
                {on && (
                    <motion.div
                        initial={{ height: 0, opacity: 0 }}
                        animate={{ height: 'auto', opacity: 1 }}
                        exit={{ height: 0, opacity: 0 }}
                        transition={ease}
                        className="grid gap-2 overflow-hidden"
                    >
                        <div className="flex flex-wrap items-center gap-3 p-0.5">
                            <ZenInput
                                type="number"
                                inputMode="numeric"
                                min={1}
                                aria-label="How long to wait"
                                aria-invalid={Boolean(error)}
                                value={
                                    Number.isFinite(minutes)
                                        ? Math.round(minutes / per)
                                        : ''
                                }
                                onChange={(event) =>
                                    onChange(
                                        event.target.value === ''
                                            ? Number.NaN
                                            : Math.max(
                                                  1,
                                                  Number(event.target.value),
                                              ) * per,
                                    )
                                }
                                className="w-28"
                            />
                            <Segmented
                                label="Unit"
                                value={unit}
                                options={WAIT_UNITS.map((item) => ({
                                    value: item.value,
                                    label: item.label,
                                }))}
                                onChange={(next) => {
                                    const count = Number.isFinite(minutes)
                                        ? Math.max(1, Math.round(minutes / per))
                                        : 1;

                                    setUnit(next);
                                    onChange(
                                        count *
                                            (WAIT_UNITS.find(
                                                (item) => item.value === next,
                                            )?.minutes ?? 1),
                                    );
                                }}
                            />
                        </div>
                        {error && (
                            <p
                                role="alert"
                                className="text-sm font-medium text-bad"
                            >
                                {error}
                            </p>
                        )}
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}

function SigningSecret({ secret }: { secret: string | null }) {
    const [shown, setShown] = useState(false);

    if (secret === null) {
        return (
            <p className="text-sm text-muted-foreground">
                Every request is signed like the webhooks in Settings. The
                signing secret of this flow shows here after you save it.
            </p>
        );
    }

    return (
        <div className="grid gap-2">
            <p className="text-sm text-muted-foreground">
                Every request is signed with this flow&apos;s secret, the same
                way as the webhooks in Settings (webhook-id, webhook-timestamp,
                webhook-signature).
            </p>
            <div className="flex flex-wrap items-center gap-2">
                <code
                    data-test="flow-signing-secret"
                    className="min-w-0 flex-1 rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 font-mono text-sm break-all"
                >
                    {shown ? secret : `${secret.slice(0, 10)}${'•'.repeat(18)}`}
                </code>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    onClick={() => setShown(!shown)}
                >
                    {shown ? 'Hide' : 'Show'}
                </Button>
            </div>
        </div>
    );
}
