import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Plus } from 'lucide-react';
import { AnimatePresence } from 'motion/react';
import { useEffect, useRef, useState } from 'react';
import WebhookController from '@/actions/App/Http/Controllers/Settings/WebhookController';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/zen/empty-state';
import { SettingsSection } from '@/components/zen/settings-section';
import { ConfirmDialog } from '@/features/webhooks/confirm-dialog';
import { EndpointCard } from '@/features/webhooks/endpoint-card';
import type { EndpointAction } from '@/features/webhooks/endpoint-card';
import { EndpointDialog } from '@/features/webhooks/endpoint-dialog';
import { SecretReveal } from '@/features/webhooks/secret-reveal';
import type {
    RevealedSecret,
    WebhookDelivery,
    WebhookChannelOption,
    WebhookEndpoint,
    WebhookEventOption,
} from '@/features/webhooks/types';
import SettingsLayout from '@/layouts/settings/layout';
import { edit as editWorkspace } from '@/routes/teams';

type Props = {
    team: { id: number; name: string; slug: string };
    endpoints: WebhookEndpoint[];
    /** Every event an endpoint can ask for. */
    events: WebhookEventOption[];
    limit: { used: number; allowed: number };
    /** False when the workspace's plan has no API access. */
    available: boolean;
    /** Where the plan is changed, for "See plans". */
    upgradeUrl: string;
    /** Connected channels: an endpoint can be limited to events about some of them. */
    channels: WebhookChannelOption[];
    can: { manage: boolean };
    /** A signing secret that was just made or replaced: shown once. */
    secret: RevealedSecret | null;
};

type Editing = { endpoint: WebhookEndpoint | null };
type Confirming = { kind: 'delete' | 'rotate'; endpoint: WebhookEndpoint };
type Busy = { id: string; action: string };

const headers = [
    {
        name: 'webhook-id',
        text: 'The ID of the event. It stays the same on every retry and resend, so use it to ignore an event you already handled.',
    },
    {
        name: 'webhook-timestamp',
        text: 'When this attempt was sent, in Unix seconds. Refuse anything older than five minutes.',
    },
    {
        name: 'webhook-signature',
        text: 'v1, then the base64 HMAC-SHA256 of "id.timestamp.body", keyed with the bytes after whsec_ in your secret.',
    },
];

export default function Webhooks({
    team,
    endpoints,
    events,
    limit,
    available,
    upgradeUrl,
    channels,
    can,
    secret,
}: Props) {
    const [now] = useState(() => Date.now());
    const [editing, setEditing] = useState<Editing | null>(null);
    const [confirming, setConfirming] = useState<Confirming | null>(null);
    const [busy, setBusy] = useState<Busy | null>(null);
    const [hiddenSecret, setHiddenSecret] = useState<string | null>(null);
    const reveal = useRef<HTMLDivElement>(null);

    const shownSecret =
        secret && secret.secret !== hiddenSecret ? secret : null;
    const full = limit.used >= limit.allowed;
    const canAdd = can.manage && available && !full;

    // A new secret appears at the top: bring it into view wherever the member was.
    useEffect(() => {
        if (shownSecret) {
            reveal.current?.scrollIntoView({
                behavior: 'smooth',
                block: 'center',
            });
        }
    }, [shownSecret]);

    const run = (
        endpoint: WebhookEndpoint,
        action: string,
        visit: (options: {
            preserveScroll: boolean;
            onFinish: () => void;
        }) => void,
    ) => {
        setBusy({ id: endpoint.id, action });
        visit({
            preserveScroll: true,
            onFinish: () => {
                setBusy(null);
                setConfirming(null);
            },
        });
    };

    const args = (endpoint: WebhookEndpoint) => ({
        team: team.slug,
        webhook: endpoint.id,
    });

    const act = (action: EndpointAction, endpoint: WebhookEndpoint) => {
        switch (action) {
            case 'edit':
                setEditing({ endpoint });
                break;
            case 'delete':
            case 'rotate':
                setConfirming({ kind: action, endpoint });
                break;
            case 'test':
                run(endpoint, 'test', (options) =>
                    router.post(
                        WebhookController.test(args(endpoint)).url,
                        {},
                        options,
                    ),
                );
                break;
            case 'pause':
            case 'enable':
                run(endpoint, action, (options) =>
                    router.patch(
                        WebhookController.update(args(endpoint)).url,
                        { status: action === 'pause' ? 'paused' : 'enabled' },
                        options,
                    ),
                );
                break;
        }
    };

    const confirm = () => {
        if (!confirming) {
            return;
        }

        const { kind, endpoint } = confirming;

        run(endpoint, kind, (options) =>
            kind === 'delete'
                ? router.delete(
                      WebhookController.destroy(args(endpoint)).url,
                      options,
                  )
                : router.post(
                      WebhookController.rotate(args(endpoint)).url,
                      {},
                      options,
                  ),
        );
    };

    const resend = (endpoint: WebhookEndpoint, delivery: WebhookDelivery) =>
        run(endpoint, 'resend', (options) =>
            router.post(
                WebhookController.resend({
                    ...args(endpoint),
                    delivery: delivery.id,
                }).url,
                {},
                options,
            ),
        );

    const addButton = canAdd && (
        <Button
            size="lg"
            data-test="webhook-add"
            onClick={() => setEditing({ endpoint: null })}
        >
            <Plus /> Add endpoint
        </Button>
    );

    return (
        <SettingsLayout
            lead="Workspace"
            accent="webhooks"
            description={`Get a signed request at your own address the moment something happens in ${team.name}.`}
            actions={addButton}
        >
            <Head title={`Webhooks · ${team.name}`} />

            <div>
                <Link
                    href={editWorkspace(team.slug)}
                    className="inline-flex items-center gap-2 rounded-full text-[15px] font-semibold text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    <ArrowLeft className="size-4" /> {team.name} settings
                </Link>
            </div>

            <div ref={reveal}>
                <AnimatePresence>
                    {shownSecret && (
                        <SecretReveal
                            key={shownSecret.secret}
                            secret={shownSecret.secret}
                            url={
                                endpoints.find(
                                    (endpoint) =>
                                        endpoint.id === shownSecret.endpointId,
                                )?.url ?? null
                            }
                            onDismiss={() =>
                                setHiddenSecret(shownSecret.secret)
                            }
                        />
                    )}
                </AnimatePresence>
            </div>

            {!available && (
                <div
                    role="status"
                    data-test="webhook-unavailable"
                    className="rounded-2xl border border-warn/30 bg-warn/10 px-4 py-3 text-[15px] font-medium text-warn"
                >
                    Webhooks come with API access, which the plan of this
                    workspace does not include.
                    {endpoints.length > 0 &&
                        ' The endpoints below are kept, but nothing is sent to them.'}{' '}
                    <a
                        href={upgradeUrl}
                        data-test="webhook-see-plans"
                        className="font-semibold underline underline-offset-4 hover:text-foreground"
                    >
                        See plans
                    </a>
                </div>
            )}

            {endpoints.length === 0 ? (
                <EmptyState title="No endpoints yet" action={addButton}>
                    Add the address of your server and pick the events you care
                    about: a post that went out, a post that failed, a channel
                    that needs to be reconnected. Zenister signs every request
                    and tries again when your server is down.
                </EmptyState>
            ) : (
                endpoints.map((endpoint) => (
                    <EndpointCard
                        key={endpoint.id}
                        endpoint={endpoint}
                        channels={channels}
                        canManage={can.manage}
                        now={now}
                        busy={busy?.id === endpoint.id ? busy.action : null}
                        onAction={act}
                        onResend={resend}
                    />
                ))
            )}

            {endpoints.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {limit.used} of {limit.allowed} endpoints used.
                    {full && ' Delete one to add another.'}
                </p>
            )}

            <SettingsSection
                title="Checking a request"
                description="Every request is a POST with a JSON body and these three headers. Check the signature against the raw body, before parsing it."
            >
                <dl className="grid gap-2">
                    {headers.map((header) => (
                        <div
                            key={header.name}
                            className="rounded-2xl border border-white/10 bg-panel-2 p-4"
                        >
                            <dt className="font-mono text-sm font-semibold">
                                {header.name}
                            </dt>
                            <dd className="mt-1 text-[15px] text-muted-foreground">
                                {header.text}
                            </dd>
                        </div>
                    ))}
                </dl>
                <p className="text-[15px] text-muted-foreground">
                    Answer with any 2xx status within 10 seconds. Anything else
                    is tried again up to 8 times over about two days, then the
                    event can still be resent from the log for 30 days.
                </p>
            </SettingsSection>

            {can.manage && (
                <EndpointDialog
                    open={editing !== null}
                    endpoint={editing?.endpoint ?? null}
                    workspace={team.slug}
                    events={events}
                    channels={channels}
                    onClose={() => setEditing(null)}
                />
            )}

            <ConfirmDialog
                open={confirming?.kind === 'delete'}
                title="Delete this endpoint?"
                confirm="Delete endpoint"
                cancel="Keep endpoint"
                tone="danger"
                busy={busy !== null}
                onConfirm={confirm}
                onClose={() => setConfirming(null)}
            >
                Zenister stops sending events to{' '}
                <span className="font-mono text-sm break-all text-foreground">
                    {confirming?.endpoint.url}
                </span>{' '}
                and deletes its delivery log. Events still waiting for a retry
                are dropped. This cannot be undone.
            </ConfirmDialog>

            <ConfirmDialog
                open={confirming?.kind === 'rotate'}
                title="Make a new signing secret?"
                confirm="Make new secret"
                cancel="Keep current secret"
                busy={busy !== null}
                onConfirm={confirm}
                onClose={() => setConfirming(null)}
            >
                You get a new secret to put on your server. The current one
                keeps working for 24 hours, and in that time every request is
                signed with both, so nothing is lost while you switch.
            </ConfirmDialog>
        </SettingsLayout>
    );
}
