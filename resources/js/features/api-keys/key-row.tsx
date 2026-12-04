import { Button } from '@/components/ui/button';
import { SettingsRow } from '@/components/zen/settings-section';
import { formatDay, lastUsed } from '@/features/api-keys/format';
import type { ApiKey, ApiScopeOption } from '@/features/api-keys/types';
import { cn } from '@/lib/utils';

type Props = {
    apiKey: ApiKey;
    scopes: ApiScopeOption[];
    /** Absent for a key that is already revoked. */
    onRevoke?: () => void;
};

/** Live or test, as a dot and a word so colour is never the only signal. */
function ModeBadge({ mode }: { mode: ApiKey['mode'] }) {
    return (
        <span
            data-test="api-key-mode-badge"
            className="inline-flex h-7 shrink-0 items-center gap-2 rounded-full border border-white/10 bg-background px-2.5 text-[13px] font-medium"
        >
            <span
                aria-hidden
                className={cn(
                    'size-2 rounded-full',
                    mode === 'live' ? 'bg-ok' : 'bg-warn',
                )}
            />
            {mode === 'live' ? 'Live' : 'Test'}
        </span>
    );
}

/** One key in the list: what it is called, what it may do and when it was used. */
export function KeyRow({ apiKey, scopes, onRevoke }: Props) {
    const revoked = apiKey.revoked_at !== null;

    const facts = [
        revoked
            ? `Revoked ${formatDay(apiKey.revoked_at)}`
            : lastUsed(apiKey.last_used_at),
        `Created ${formatDay(apiKey.created_at)}${apiKey.created_by ? ` by ${apiKey.created_by}` : ''}`,
    ];

    if (!revoked && apiKey.expires_at) {
        facts.push(
            apiKey.expired
                ? `Expired ${formatDay(apiKey.expires_at)}`
                : `Expires ${formatDay(apiKey.expires_at)}`,
        );
    }

    return (
        <SettingsRow
            data-test="api-key-row"
            className={cn(
                'sm:items-start',
                (revoked || apiKey.expired) && 'opacity-60',
            )}
        >
            <div className="flex min-w-0 flex-1 flex-col gap-2.5">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <p className="truncate text-base font-semibold">
                        {apiKey.name}
                    </p>
                    <ModeBadge mode={apiKey.mode} />
                </div>

                <code className="font-mono text-sm break-all text-muted-foreground">
                    {apiKey.masked}
                </code>

                <ul className="flex flex-wrap gap-1.5" aria-label="Scopes">
                    {apiKey.scopes.map((value) => (
                        <li
                            key={value}
                            title={
                                scopes.find((scope) => scope.value === value)
                                    ?.description
                            }
                            className="rounded-full border border-white/10 px-2.5 py-0.5 font-mono text-xs text-muted-foreground"
                        >
                            {value}
                        </li>
                    ))}
                </ul>

                <p className="text-sm text-muted-foreground">
                    {facts.join(' · ')}
                </p>
            </div>

            {onRevoke && (
                <Button
                    variant="outline"
                    size="sm"
                    data-test="api-key-revoke"
                    aria-label={`Revoke ${apiKey.name}`}
                    className="shrink-0 self-start hover:border-bad/50 hover:text-bad"
                    onClick={onRevoke}
                >
                    Revoke
                </Button>
            )}
        </SettingsRow>
    );
}
