import { Head, usePage } from '@inertiajs/react';
import { Check, Copy, Plus } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    SettingsRow,
    SettingsSection,
} from '@/components/zen/settings-section';
import { CreateKeyDialog } from '@/features/api-keys/create-key-dialog';
import { KeyReveal } from '@/features/api-keys/key-reveal';
import { KeyRow } from '@/features/api-keys/key-row';
import { RevokeKeyDialog } from '@/features/api-keys/revoke-key-dialog';
import type {
    ApiKey,
    ApiScopeOption,
    NewApiKey,
} from '@/features/api-keys/types';
import { useClipboard } from '@/hooks/use-clipboard';
import SettingsLayout from '@/layouts/settings/layout';
import { fadeUp } from '@/lib/motion';

type Props = {
    workspace: { name: string; slug: string };
    /** False when the workspace's plan has no API access. */
    apiEnabled: boolean;
    /** Where the API lives, e.g. `https://app.zenister.ai/api/v1`. */
    baseUrl: string;
    scopes: ApiScopeOption[];
    keys: ApiKey[];
    revokedKeys: ApiKey[];
};

export default function ApiKeys({
    workspace,
    apiEnabled,
    baseUrl,
    scopes,
    keys,
    revokedKeys,
}: Props) {
    // The new key arrives once, as flash data, right after it was created.
    const fresh =
        (usePage().flash as { apiKey?: NewApiKey } | undefined)?.apiKey ?? null;

    const [revealed, setRevealed] = useState<NewApiKey | null>(fresh);
    const [seen, setSeen] = useState<string | null>(fresh?.id ?? null);
    const [creating, setCreating] = useState(false);
    const [revoking, setRevoking] = useState<ApiKey | null>(null);

    const [, copy] = useClipboard();
    const [copied, setCopied] = useState(false);

    // A second key created without leaving the page replaces the first on show.
    if (fresh && fresh.id !== seen) {
        setSeen(fresh.id);
        setRevealed(fresh);
    }

    const copyBaseUrl = async () => {
        if (await copy(baseUrl)) {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        }
    };

    const create = (
        <Button
            data-test="api-key-create"
            disabled={!apiEnabled}
            onClick={() => setCreating(true)}
        >
            <Plus /> Create key
        </Button>
    );

    return (
        <SettingsLayout
            lead="API"
            accent="keys"
            description={`Let your own code and tools work in ${workspace.name}: read channels, upload media, write and schedule posts.`}
        >
            <Head title="API keys" />

            <AnimatePresence initial={false}>
                {revealed && (
                    <KeyReveal
                        key={revealed.id}
                        apiKey={revealed}
                        onDismiss={() => setRevealed(null)}
                    />
                )}
            </AnimatePresence>

            {!apiEnabled && (
                <motion.div
                    variants={fadeUp}
                    role="status"
                    data-test="api-not-in-plan"
                    className="rounded-[22px] border border-warn/30 bg-warn/10 p-5 text-[15px] text-pretty sm:p-6"
                >
                    <p className="font-semibold text-warn">
                        API access is not part of this workspace&apos;s plan.
                    </p>
                    <p className="mt-1 text-muted-foreground">
                        Keys cannot be created, and requests with an existing
                        key are refused until the plan includes it.
                    </p>
                </motion.div>
            )}

            <SettingsSection
                title="Keys"
                description={
                    keys.length === 0
                        ? 'No keys yet. A key belongs to this workspace and acts as the person who created it.'
                        : `${keys.length} ${keys.length === 1 ? 'key' : 'keys'} in this workspace. A key acts as the person who created it.`
                }
                action={create}
            >
                {keys.length > 0 && (
                    <div className="grid gap-2">
                        {keys.map((apiKey) => (
                            <KeyRow
                                key={apiKey.id}
                                apiKey={apiKey}
                                scopes={scopes}
                                onRevoke={() => setRevoking(apiKey)}
                            />
                        ))}
                    </div>
                )}
            </SettingsSection>

            <SettingsSection
                title="Using a key"
                description="Send the key with every request. Each key works in this workspace only, so no request has a workspace in it."
            >
                <SettingsRow>
                    <div className="min-w-0">
                        <p className="text-sm text-muted-foreground">
                            Base address
                        </p>
                        <code
                            data-test="api-base-url"
                            className="font-mono text-[15px] break-all"
                        >
                            {baseUrl}
                        </code>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        className="shrink-0"
                        onClick={copyBaseUrl}
                    >
                        {copied ? <Check /> : <Copy />}
                        {copied ? 'Copied' : 'Copy'}
                    </Button>
                </SettingsRow>

                <pre className="overflow-x-auto rounded-2xl border border-white/10 bg-background p-4 font-mono text-sm leading-relaxed text-muted-foreground">
                    <code>
                        {`curl ${baseUrl}/workspace \\\n  -H "Authorization: Bearer `}
                        <span className="text-foreground">zen_live_…</span>
                        {`"`}
                    </code>
                </pre>
            </SettingsSection>

            {revokedKeys.length > 0 && (
                <SettingsSection
                    title="Revoked"
                    description="These keys no longer work. They stay listed so older posts and the audit log can still name them."
                >
                    <div className="grid gap-2">
                        {revokedKeys.map((apiKey) => (
                            <KeyRow
                                key={apiKey.id}
                                apiKey={apiKey}
                                scopes={scopes}
                            />
                        ))}
                    </div>
                </SettingsSection>
            )}

            <CreateKeyDialog
                open={creating}
                workspace={workspace.slug}
                scopes={scopes}
                onClose={() => setCreating(false)}
            />

            <RevokeKeyDialog
                workspace={workspace.slug}
                apiKey={revoking}
                onClose={() => setRevoking(null)}
            />
        </SettingsLayout>
    );
}
