import { useForm } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import WebhookController from '@/actions/App/Http/Controllers/Settings/WebhookController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { FieldError, ZenInput } from '@/components/zen/form';
import { PlatformIcon } from '@/components/zen/platform-icon';
import type {
    WebhookChannelOption,
    WebhookEndpoint,
    WebhookEventOption,
} from '@/features/webhooks/types';
import { ease } from '@/lib/motion';
import { cn } from '@/lib/utils';

type Props = {
    open: boolean;
    /** The endpoint being edited; `null` adds a new one. */
    endpoint: WebhookEndpoint | null;
    workspace: string;
    events: WebhookEventOption[];
    /** Connected channels the endpoint can be limited to. */
    channels: WebhookChannelOption[];
    onClose: () => void;
};

const segment =
    'h-10 rounded-full text-[15px] font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground';

/** Add an endpoint (live or test), or change the address, description, channels and events of one. */
export function EndpointDialog({
    open,
    endpoint,
    workspace,
    events,
    channels,
    onClose,
}: Props) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-xl">
                {open && (
                    <EndpointForm
                        key={endpoint?.id ?? 'new'}
                        endpoint={endpoint}
                        workspace={workspace}
                        events={events}
                        channels={channels}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function EndpointForm({
    endpoint,
    workspace,
    events,
    channels,
    onClose,
}: Omit<Props, 'open'>) {
    const form = useForm({
        url: endpoint?.url ?? '',
        description: endpoint?.description ?? '',
        events: endpoint?.events ?? ['*'],
        // Empty = every channel.
        channel_ids: endpoint?.channel_ids ?? [],
        livemode: endpoint?.livemode ?? true,
    });
    // "Only some" stays open while nothing is ticked yet.
    const [someChannels, setSomeChannels] = useState(
        (endpoint?.channel_ids ?? []).length > 0,
    );
    // Channels the endpoint is limited to that are no longer connected still count until they are unticked.
    const known = new Set(channels.map((channel) => channel.id));
    const gone = form.data.channel_ids.filter((id) => !known.has(id));

    const toggleChannel = (id: string) =>
        form.setData(
            'channel_ids',
            form.data.channel_ids.includes(id)
                ? form.data.channel_ids.filter((entry) => entry !== id)
                : [...form.data.channel_ids, id],
        );

    const all = form.data.events.includes('*');
    const groups = [...new Set(events.map((event) => event.group))];

    const toggle = (name: string) => {
        const picked = form.data.events.filter((event) => event !== '*');

        form.setData(
            'events',
            picked.includes(name)
                ? picked.filter((event) => event !== name)
                : [...picked, name],
        );
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: onClose };

        if (endpoint) {
            form.patch(
                WebhookController.update({
                    team: workspace,
                    webhook: endpoint.id,
                }).url,
                options,
            );
        } else {
            form.post(
                WebhookController.store({ team: workspace }).url,
                options,
            );
        }
    };

    return (
        <form onSubmit={submit} className="grid gap-6">
            <DialogHeader>
                <DialogTitle>
                    {endpoint ? 'Edit endpoint' : 'Add an endpoint'}
                </DialogTitle>
                <DialogDescription>
                    Zenister sends a signed POST request to this address every
                    time one of the events you pick happens.
                </DialogDescription>
            </DialogHeader>

            <div className="grid gap-2">
                <Label htmlFor="webhook-url" className="text-[15px]">
                    Address
                </Label>
                <ZenInput
                    id="webhook-url"
                    name="url"
                    type="url"
                    inputMode="url"
                    data-test="webhook-url"
                    value={form.data.url}
                    onChange={(event) =>
                        form.setData('url', event.target.value)
                    }
                    placeholder="https://example.com/hooks/zenister"
                    autoComplete="off"
                    spellCheck={false}
                    aria-invalid={Boolean(form.errors.url)}
                    className="font-mono"
                    required
                />
                <p className="text-sm text-muted-foreground">
                    Must start with https:// and be reachable from the internet.
                </p>
                <FieldError message={form.errors.url} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="webhook-description" className="text-[15px]">
                    Description{' '}
                    <span className="font-normal text-muted-foreground">
                        (optional)
                    </span>
                </Label>
                <ZenInput
                    id="webhook-description"
                    name="description"
                    data-test="webhook-description"
                    value={form.data.description}
                    onChange={(event) =>
                        form.setData('description', event.target.value)
                    }
                    placeholder="Production server"
                    maxLength={200}
                    aria-invalid={Boolean(form.errors.description)}
                />
                <FieldError message={form.errors.description} />
            </div>

            {!endpoint && (
                <fieldset className="grid gap-2">
                    <legend className="mb-2 text-[15px] font-medium">
                        Mode
                    </legend>
                    <div
                        role="radiogroup"
                        aria-label="Mode"
                        className="grid grid-cols-2 gap-1.5 rounded-full border border-white/10 bg-panel-2 p-1"
                    >
                        {[
                            { value: true, label: 'Live' },
                            { value: false, label: 'Test' },
                        ].map((option) => (
                            <button
                                key={option.label}
                                type="button"
                                role="radio"
                                aria-checked={
                                    form.data.livemode === option.value
                                }
                                data-test={
                                    option.value
                                        ? 'webhook-mode-live'
                                        : 'webhook-mode-test'
                                }
                                onClick={() =>
                                    form.setData('livemode', option.value)
                                }
                                className={cn(
                                    segment,
                                    form.data.livemode === option.value
                                        ? 'bg-foreground text-background'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {form.data.livemode
                            ? 'Gets everything that really happens in this workspace.'
                            : 'Only gets the events of posts made with a test API key, which are never really published. The mode cannot be changed later.'}
                    </p>
                    <FieldError message={form.errors.livemode} />
                </fieldset>
            )}

            {(channels.length > 0 || gone.length > 0) && (
                <fieldset className="grid gap-3">
                    <legend className="mb-3 text-[15px] font-medium">
                        Channels
                    </legend>
                    <div
                        role="radiogroup"
                        aria-label="Which channels"
                        className="grid grid-cols-2 gap-1.5 rounded-full border border-white/10 bg-panel-2 p-1"
                    >
                        {[
                            { value: false, label: 'All channels' },
                            { value: true, label: 'Only some' },
                        ].map((option) => (
                            <button
                                key={option.label}
                                type="button"
                                role="radio"
                                aria-checked={someChannels === option.value}
                                data-test={
                                    option.value
                                        ? 'webhook-channels-some'
                                        : 'webhook-channels-all'
                                }
                                onClick={() => {
                                    setSomeChannels(option.value);

                                    if (!option.value) {
                                        form.setData('channel_ids', []);
                                    }
                                }}
                                className={cn(
                                    segment,
                                    someChannels === option.value
                                        ? 'bg-foreground text-background'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>

                    <AnimatePresence initial={false} mode="wait">
                        {someChannels ? (
                            <motion.div
                                key="some"
                                initial={{ opacity: 0, height: 0 }}
                                animate={{ opacity: 1, height: 'auto' }}
                                exit={{ opacity: 0, height: 0 }}
                                transition={ease}
                                className="grid grid-cols-[minmax(0,1fr)] gap-1.5 overflow-hidden"
                            >
                                {channels.map((channel) => {
                                    const checked =
                                        form.data.channel_ids.includes(
                                            channel.id,
                                        );

                                    return (
                                        <button
                                            key={channel.id}
                                            type="button"
                                            role="checkbox"
                                            aria-checked={checked}
                                            data-test="webhook-channel"
                                            data-channel={channel.id}
                                            onClick={() =>
                                                toggleChannel(channel.id)
                                            }
                                            className={cn(
                                                'flex min-w-0 items-center gap-3 rounded-2xl border px-3.5 py-2.5 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                                checked
                                                    ? 'border-foreground/60 bg-white/5'
                                                    : 'border-white/10 bg-panel-2 hover:border-white/25',
                                            )}
                                        >
                                            <span
                                                aria-hidden
                                                className={cn(
                                                    'grid size-5 shrink-0 place-items-center rounded-md border transition-colors',
                                                    checked
                                                        ? 'border-foreground bg-foreground text-background'
                                                        : 'border-white/25',
                                                )}
                                            >
                                                {checked && (
                                                    <Check className="size-3.5" />
                                                )}
                                            </span>
                                            <PlatformIcon
                                                platform={channel.platform}
                                                size="sm"
                                            />
                                            <span className="min-w-0 flex-1 truncate text-[15px] font-semibold">
                                                {channel.name}
                                            </span>
                                            {channel.handle && (
                                                <span className="hidden max-w-40 shrink-0 truncate text-sm text-muted-foreground sm:block">
                                                    {channel.handle}
                                                </span>
                                            )}
                                        </button>
                                    );
                                })}
                                {gone.length > 0 && (
                                    <button
                                        type="button"
                                        data-test="webhook-channels-gone"
                                        onClick={() =>
                                            form.setData(
                                                'channel_ids',
                                                form.data.channel_ids.filter(
                                                    (id) => known.has(id),
                                                ),
                                            )
                                        }
                                        className="justify-self-start text-sm text-muted-foreground underline underline-offset-4 hover:text-foreground"
                                    >
                                        Also limited to {gone.length}{' '}
                                        disconnected channel
                                        {gone.length === 1 ? '' : 's'}. Remove
                                    </button>
                                )}
                                <p className="text-sm text-muted-foreground">
                                    Events about other channels are not sent
                                    here. Events that are not about a channel
                                    (media, plan limits) always are.
                                </p>
                            </motion.div>
                        ) : (
                            <motion.p
                                key="all"
                                initial={{ opacity: 0 }}
                                animate={{ opacity: 1 }}
                                exit={{ opacity: 0 }}
                                transition={ease}
                                className="text-sm text-muted-foreground"
                            >
                                Events about every channel, including ones
                                connected later.
                            </motion.p>
                        )}
                    </AnimatePresence>

                    <FieldError message={form.errors.channel_ids} />
                </fieldset>
            )}

            <fieldset className="grid gap-3">
                <legend className="mb-3 text-[15px] font-medium">Events</legend>

                <div
                    role="radiogroup"
                    aria-label="Which events"
                    className="grid grid-cols-2 gap-1.5 rounded-full border border-white/10 bg-panel-2 p-1"
                >
                    {[
                        { value: true, label: 'All events' },
                        { value: false, label: 'Only some' },
                    ].map((option) => (
                        <button
                            key={option.label}
                            type="button"
                            role="radio"
                            aria-checked={all === option.value}
                            data-test={
                                option.value
                                    ? 'webhook-events-all'
                                    : 'webhook-events-some'
                            }
                            onClick={() =>
                                form.setData(
                                    'events',
                                    option.value
                                        ? ['*']
                                        : endpoint &&
                                            !endpoint.events.includes('*')
                                          ? endpoint.events
                                          : [],
                                )
                            }
                            className={cn(
                                'h-10 rounded-full text-[15px] font-semibold transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                all === option.value
                                    ? 'bg-foreground text-background'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {option.label}
                        </button>
                    ))}
                </div>

                <AnimatePresence initial={false} mode="wait">
                    {all ? (
                        <motion.p
                            key="all"
                            initial={{ opacity: 0 }}
                            animate={{ opacity: 1 }}
                            exit={{ opacity: 0 }}
                            transition={ease}
                            className="text-sm text-muted-foreground"
                        >
                            Every event, including ones Zenister adds later.
                        </motion.p>
                    ) : (
                        <motion.div
                            key="some"
                            initial={{ opacity: 0, height: 0 }}
                            animate={{ opacity: 1, height: 'auto' }}
                            exit={{ opacity: 0, height: 0 }}
                            transition={ease}
                            className="grid gap-4 overflow-hidden"
                        >
                            {groups.map((group) => (
                                <div key={group} className="grid gap-1.5">
                                    <p className="text-[13px] font-semibold tracking-wide text-muted-foreground uppercase">
                                        {group}
                                    </p>
                                    {events
                                        .filter(
                                            (event) => event.group === group,
                                        )
                                        .map((event) => {
                                            const checked =
                                                form.data.events.includes(
                                                    event.name,
                                                );

                                            return (
                                                <button
                                                    key={event.name}
                                                    type="button"
                                                    role="checkbox"
                                                    aria-checked={checked}
                                                    data-test="webhook-event"
                                                    data-event={event.name}
                                                    onClick={() =>
                                                        toggle(event.name)
                                                    }
                                                    className={cn(
                                                        'flex items-start gap-3 rounded-2xl border px-3.5 py-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                                        checked
                                                            ? 'border-foreground/60 bg-white/5'
                                                            : 'border-white/10 bg-panel-2 hover:border-white/25',
                                                    )}
                                                >
                                                    <span
                                                        aria-hidden
                                                        className={cn(
                                                            'mt-0.5 grid size-5 shrink-0 place-items-center rounded-md border transition-colors',
                                                            checked
                                                                ? 'border-foreground bg-foreground text-background'
                                                                : 'border-white/25',
                                                        )}
                                                    >
                                                        {checked && (
                                                            <Check className="size-3.5" />
                                                        )}
                                                    </span>
                                                    <span className="min-w-0">
                                                        <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                                            <span className="font-mono text-sm font-semibold">
                                                                {event.name}
                                                            </span>
                                                            {!event.live && (
                                                                <span className="rounded-full border border-white/15 px-2 py-0.5 text-[11px] font-semibold text-muted-foreground">
                                                                    Not sent yet
                                                                </span>
                                                            )}
                                                        </span>
                                                        <span className="block text-sm text-muted-foreground">
                                                            {event.description}
                                                        </span>
                                                    </span>
                                                </button>
                                            );
                                        })}
                                </div>
                            ))}
                        </motion.div>
                    )}
                </AnimatePresence>

                <FieldError message={form.errors.events} />
            </fieldset>

            <DialogFooter>
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button
                    type="submit"
                    data-test="webhook-save"
                    disabled={
                        form.processing ||
                        form.data.url.trim() === '' ||
                        form.data.events.length === 0 ||
                        (someChannels && form.data.channel_ids.length === 0)
                    }
                >
                    {endpoint ? 'Save changes' : 'Add endpoint'}
                </Button>
            </DialogFooter>
        </form>
    );
}
