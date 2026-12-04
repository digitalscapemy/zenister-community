import { Head, router } from '@inertiajs/react';
import { Bot, Check, Copy, Unplug } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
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
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { useClipboard } from '@/hooks/use-clipboard';
import SettingsLayout from '@/layouts/settings/layout';
import { ease, fadeUp } from '@/lib/motion';
import { destroy } from '@/routes/connected-apps';

type ConnectedApp = {
    client_id: string;
    /** The name the app gave itself when it connected. */
    app: string;
    /** Null when you are no longer in the workspace the connection was made for. */
    workspace: { id: number; name: string } | null;
    scopes: { id: string; label: string }[];
    connected_at: string | null;
    last_renewed_at: string | null;
};

type Props = {
    apps: ConnectedApp[];
    /** The address an AI agent is pointed at. */
    serverUrl: string;
};

const day = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });

function formatDay(value: string | null): string | null {
    return value ? day.format(new Date(value)) : null;
}

export default function ConnectedApps({ apps, serverUrl }: Props) {
    const [copied, copy] = useClipboard();
    const [leaving, setLeaving] = useState<ConnectedApp | null>(null);
    const [processing, setProcessing] = useState(false);

    const disconnect = () => {
        if (!leaving) {
            return;
        }

        router.delete(destroy(leaving.client_id).url, {
            data: leaving.workspace ? { workspace: leaving.workspace.id } : {},
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: () => setLeaving(null),
        });
    };

    return (
        <SettingsLayout
            lead="Connected"
            accent="apps"
            description="AI agents and apps you let into your workspaces. Each one works in a single workspace, with your role there."
        >
            <Head title="Connected apps" />

            <SettingsSection
                title="Connect an AI agent"
                description="Add this address as a connector (MCP server) in Claude or another AI app. It will open Zenister and ask which workspace it may work in."
            >
                <motion.div
                    variants={fadeUp}
                    className="flex flex-col gap-2 sm:flex-row sm:items-center"
                >
                    <code
                        data-test="mcp-server-url"
                        className="min-w-0 flex-1 truncate rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 font-mono text-[15px]"
                    >
                        {serverUrl}
                    </code>
                    <Button
                        variant="secondary"
                        size="lg"
                        onClick={() => void copy(serverUrl)}
                    >
                        {copied === serverUrl ? <Check /> : <Copy />}
                        {copied === serverUrl ? 'Copied' : 'Copy'}
                    </Button>
                </motion.div>
            </SettingsSection>

            <SettingsSection
                title="Apps with access"
                description={
                    apps.length === 0
                        ? 'Nothing is connected. An app shows up here after you allow it.'
                        : 'Disconnecting takes effect on the app’s very next request.'
                }
            >
                {apps.length > 0 && (
                    <div className="grid gap-2">
                        <AnimatePresence initial={false}>
                            {apps.map((item) => (
                                <motion.div
                                    key={`${item.client_id}:${item.workspace?.id ?? 'none'}`}
                                    layout
                                    variants={fadeUp}
                                    exit={{ opacity: 0, height: 0 }}
                                    transition={ease}
                                >
                                    <SettingsRow data-test="connected-app">
                                        <div className="flex min-w-0 flex-1 items-start gap-3.5">
                                            <span
                                                aria-hidden
                                                className="grid size-11 shrink-0 place-items-center rounded-xl text-[#111]"
                                                style={{
                                                    background:
                                                        'linear-gradient(140deg, #ffb347, #ff4d9d)',
                                                }}
                                            >
                                                <Bot className="size-5" />
                                            </span>
                                            <div className="min-w-0">
                                                <p className="truncate font-display text-lg leading-tight font-extrabold tracking-[-0.02em]">
                                                    {item.app}
                                                </p>
                                                <p className="mt-0.5 text-sm text-muted-foreground">
                                                    {item.workspace
                                                        ? `Works in ${item.workspace.name}`
                                                        : 'For a workspace you are no longer in'}
                                                    {formatDay(
                                                        item.connected_at,
                                                    ) &&
                                                        ` · connected ${formatDay(item.connected_at)}`}
                                                </p>
                                                <ul className="mt-2 flex flex-wrap gap-1.5">
                                                    {item.scopes.map(
                                                        (scope) => (
                                                            <li
                                                                key={scope.id}
                                                                className="inline-flex h-7 items-center rounded-full border border-white/10 bg-panel px-2.5 text-[13px] font-medium text-muted-foreground"
                                                            >
                                                                {scope.label}
                                                            </li>
                                                        ),
                                                    )}
                                                </ul>
                                            </div>
                                        </div>

                                        <Button
                                            variant="ghost"
                                            data-test="connected-app-disconnect"
                                            onClick={() => setLeaving(item)}
                                        >
                                            <Unplug />
                                            Disconnect
                                        </Button>
                                    </SettingsRow>
                                </motion.div>
                            ))}
                        </AnimatePresence>
                    </div>
                )}
            </SettingsSection>

            <Dialog
                open={leaving !== null}
                onOpenChange={(open) => !open && setLeaving(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Disconnect {leaving?.app}?</DialogTitle>
                        <DialogDescription>
                            It will stop working
                            {leaving?.workspace && (
                                <>
                                    {' '}
                                    in{' '}
                                    <strong className="text-foreground">
                                        {leaving.workspace.name}
                                    </strong>
                                </>
                            )}{' '}
                            right away. Posts it already scheduled stay
                            scheduled. You can connect it again later.
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="secondary">Cancel</Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            data-test="connected-app-disconnect-confirm"
                            disabled={processing}
                            onClick={disconnect}
                        >
                            Disconnect
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </SettingsLayout>
    );
}
