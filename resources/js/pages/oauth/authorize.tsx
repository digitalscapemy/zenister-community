import { Head, usePage } from '@inertiajs/react';
import {
    ArrowUpRight,
    Check,
    Eye,
    Lock,
    PenLine,
    ShieldAlert,
} from 'lucide-react';
import { motion } from 'motion/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { WorkspaceTile } from '@/components/zen/account-menu';
import { FieldError, PillButton } from '@/components/zen/form';
import { RoleBadge } from '@/components/zen/role';
import { fadeUp, spring } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { TeamRole } from '@/types';

type Workspace = {
    id: number;
    name: string;
    role: TeamRole | null;
    roleLabel: string | null;
    isCurrent: boolean;
    /** Why this workspace cannot be picked; null when it can. */
    refusal: string | null;
};

type Scope = {
    id: string;
    label: string;
    description: string;
    /** True when the scope lets the app change or publish something. */
    write: boolean;
};

type Props = {
    /** `admin`: the superadmin server (/mcp/admin): no workspace, no scopes to pick. */
    mode?: 'workspace' | 'admin';
    admin?: {
        allowed: boolean;
        /** Why this account cannot connect the admin server; null when it can. */
        refusal: string | null;
        email: string;
    };
    app: {
        name: string;
        /** Where the person is sent after choosing. */
        returnsTo: string;
    };
    workspaces: Workspace[];
    scopes: Scope[];
    authToken: string;
    csrfToken: string;
    /** Address both forms post to. */
    action: string;
};

/**
 * The consent screen an AI agent or app sends people to: pick the one
 * workspace it may act in, and what it may do there.
 *
 * Both forms are plain HTML posts, not Inertia visits: the answer is a
 * redirect to the app's own address, which a background request cannot follow.
 */
export default function Authorize(props: Props) {
    if (props.mode === 'admin' && props.admin) {
        return <AdminConsent {...props} admin={props.admin} />;
    }

    return <WorkspaceConsent {...props} />;
}

/**
 * The consent screen of the superadmin MCP server: one warning, and Allow
 * only for someone who may open /admin.
 */
function AdminConsent({
    app,
    admin,
    authToken,
    csrfToken,
    action,
}: Props & { admin: NonNullable<Props['admin']> }) {
    const errors = usePage().props.errors as Record<string, string> | undefined;
    const [sending, setSending] = useState(false);

    return (
        <>
            <Head title={`Connect ${app.name} as admin`} />

            <motion.div variants={fadeUp} className="flex flex-col gap-2">
                <p className="font-display text-[26px] leading-tight font-extrabold tracking-[-0.02em] text-balance">
                    <span className="text-primary">{app.name}</span> wants to
                    run Zenister as a superadmin
                </p>
                <p className="flex items-center gap-1.5 text-sm text-muted-foreground">
                    <ArrowUpRight className="size-4 shrink-0" />
                    <span className="min-w-0 break-all">
                        Afterwards you go back to{' '}
                        <span className="font-medium text-foreground">
                            {app.returnsTo}
                        </span>
                    </span>
                </p>
            </motion.div>

            <motion.div
                variants={fadeUp}
                role="alert"
                data-test="consent-admin-warning"
                className="flex gap-3 rounded-2xl border border-red-500/40 bg-red-500/10 px-4 py-3 text-sm font-medium text-red-400"
            >
                <ShieldAlert className="mt-0.5 size-5 shrink-0" />
                <span>
                    This app will be able to act as a Zenister superadmin: see
                    and change every account, workspace, plan, coupon, connector
                    and blog post.
                </span>
            </motion.div>

            {admin.allowed ? (
                <motion.p
                    variants={fadeUp}
                    className="text-sm text-pretty text-muted-foreground"
                >
                    It acts as{' '}
                    <span className="font-medium text-foreground">
                        {admin.email}
                    </span>
                    . Everything it does is in the audit log under your name,
                    and you can revoke it at any time in the admin panel,
                    System, AI agent (MCP).
                </motion.p>
            ) : (
                <motion.p
                    variants={fadeUp}
                    role="alert"
                    data-test="consent-admin-refusal"
                    className="flex items-center gap-2 rounded-2xl border border-warn/30 bg-warn/10 px-4 py-3 text-sm font-medium text-warn"
                >
                    <Lock className="size-4 shrink-0" />
                    {admin.refusal}
                </motion.p>
            )}

            <FieldError message={errors?.admin} />

            <motion.div variants={fadeUp} className="flex flex-col gap-2">
                {admin.allowed && (
                    <form
                        method="post"
                        action={action}
                        onSubmit={() => setSending(true)}
                    >
                        <input type="hidden" name="_token" value={csrfToken} />
                        <input
                            type="hidden"
                            name="auth_token"
                            value={authToken}
                        />
                        <input type="hidden" name="mode" value="admin" />
                        <PillButton
                            type="submit"
                            disabled={sending}
                            className="w-full"
                            data-test="consent-allow"
                        >
                            Allow {app.name} as superadmin
                        </PillButton>
                    </form>
                )}

                <form method="post" action={action}>
                    <input type="hidden" name="_token" value={csrfToken} />
                    <input type="hidden" name="_method" value="DELETE" />
                    <input type="hidden" name="auth_token" value={authToken} />
                    <Button
                        type="submit"
                        variant="ghost"
                        size="lg"
                        className="w-full"
                        data-test="consent-cancel"
                    >
                        {admin.allowed ? 'Cancel' : 'Go back to the app'}
                    </Button>
                </form>
            </motion.div>
        </>
    );
}

function WorkspaceConsent({
    app,
    workspaces,
    scopes,
    authToken,
    csrfToken,
    action,
}: Props) {
    const errors = usePage().props.errors as Record<string, string> | undefined;
    const available = workspaces.filter((workspace) => !workspace.refusal);

    const [workspace, setWorkspace] = useState<number | null>(
        (available.find((item) => item.isCurrent) ?? available[0])?.id ?? null,
    );
    const [granted, setGranted] = useState<string[]>(
        scopes.map((scope) => scope.id),
    );
    const [sending, setSending] = useState(false);

    const toggle = (id: string) =>
        setGranted((current) =>
            current.includes(id)
                ? current.filter((item) => item !== id)
                : [...current, id],
        );

    const canAllow = workspace !== null && granted.length > 0 && !sending;

    return (
        <>
            <Head title={`Connect ${app.name}`} />

            <motion.div variants={fadeUp} className="flex flex-col gap-2">
                <p className="font-display text-[26px] leading-tight font-extrabold tracking-[-0.02em] text-balance">
                    <span className="text-primary">{app.name}</span> wants to
                    work in Zenister for you
                </p>
                <p className="flex items-center gap-1.5 text-sm text-muted-foreground">
                    <ArrowUpRight className="size-4 shrink-0" />
                    <span className="min-w-0 break-all">
                        Afterwards you go back to{' '}
                        <span className="font-medium text-foreground">
                            {app.returnsTo}
                        </span>
                    </span>
                </p>
            </motion.div>

            <form
                id="allow-form"
                method="post"
                action={action}
                onSubmit={() => setSending(true)}
                className="flex flex-col gap-5"
            >
                <input type="hidden" name="_token" value={csrfToken} />
                <input type="hidden" name="auth_token" value={authToken} />
                {workspace !== null && (
                    <input type="hidden" name="workspace" value={workspace} />
                )}
                {granted.map((id) => (
                    <input key={id} type="hidden" name="scopes[]" value={id} />
                ))}

                <motion.fieldset variants={fadeUp} className="grid gap-2">
                    <legend
                        id="workspace-label"
                        className="mb-2 text-[15px] font-semibold"
                    >
                        Which workspace?
                    </legend>

                    <div
                        role="radiogroup"
                        aria-labelledby="workspace-label"
                        className="grid max-h-[260px] gap-2 overflow-y-auto pr-1"
                    >
                        {workspaces.map((item) => {
                            const selected = item.id === workspace;
                            const disabled = item.refusal !== null;

                            return (
                                <motion.button
                                    key={item.id}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    disabled={disabled}
                                    data-test="consent-workspace"
                                    onClick={() => setWorkspace(item.id)}
                                    whileTap={
                                        disabled ? undefined : { scale: 0.985 }
                                    }
                                    transition={spring}
                                    className={cn(
                                        'flex items-center gap-3 rounded-2xl border bg-panel-2 px-3.5 py-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                        selected
                                            ? 'border-primary'
                                            : 'border-white/10',
                                        disabled
                                            ? 'cursor-not-allowed opacity-55'
                                            : !selected &&
                                                  'hover:border-white/25',
                                    )}
                                >
                                    <WorkspaceTile name={item.name} />
                                    <span className="min-w-0 flex-1">
                                        <span className="block truncate text-[15px] font-semibold">
                                            {item.name}
                                        </span>
                                        {disabled ? (
                                            <span className="mt-0.5 flex items-center gap-1.5 text-sm text-muted-foreground">
                                                <Lock className="size-3.5 shrink-0" />
                                                {item.refusal}
                                            </span>
                                        ) : (
                                            item.role &&
                                            item.roleLabel && (
                                                <RoleBadge
                                                    role={item.role}
                                                    label={`Acts as ${item.roleLabel}`}
                                                    className="mt-1.5 h-7 text-[13px]"
                                                />
                                            )
                                        )}
                                    </span>
                                    <span
                                        aria-hidden
                                        className={cn(
                                            'grid size-6 shrink-0 place-items-center rounded-full border',
                                            selected
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'border-white/20',
                                        )}
                                    >
                                        {selected && (
                                            <Check
                                                className="size-4"
                                                strokeWidth={3}
                                            />
                                        )}
                                    </span>
                                </motion.button>
                            );
                        })}
                    </div>

                    {available.length === 0 && (
                        <p
                            role="alert"
                            className="rounded-2xl border border-warn/30 bg-warn/10 px-4 py-3 text-sm font-medium text-warn"
                        >
                            None of your workspaces can connect an app right
                            now. Ask a workspace owner about the plan.
                        </p>
                    )}
                    <FieldError message={errors?.workspace} />
                </motion.fieldset>

                <motion.fieldset variants={fadeUp} className="grid gap-2">
                    <legend className="mb-2 text-[15px] font-semibold">
                        What it may do there
                    </legend>

                    <ul className="grid gap-1.5">
                        {scopes.map((scope) => {
                            const checked = granted.includes(scope.id);
                            const Icon = scope.write ? PenLine : Eye;

                            return (
                                <li key={scope.id}>
                                    <button
                                        type="button"
                                        role="checkbox"
                                        aria-checked={checked}
                                        data-test="consent-scope"
                                        data-scope={scope.id}
                                        onClick={() => toggle(scope.id)}
                                        className="flex w-full items-center gap-3 rounded-2xl px-2 py-2 text-left transition-colors outline-none hover:bg-white/5 focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        <span
                                            aria-hidden
                                            className={cn(
                                                'grid size-6 shrink-0 place-items-center rounded-lg border transition-colors',
                                                checked
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-white/20',
                                            )}
                                        >
                                            {checked && (
                                                <Check
                                                    className="size-4"
                                                    strokeWidth={3}
                                                />
                                            )}
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="flex items-center gap-1.5 text-[15px] font-medium">
                                                <Icon
                                                    className={cn(
                                                        'size-4 shrink-0',
                                                        scope.write
                                                            ? 'text-primary'
                                                            : 'text-muted-foreground',
                                                    )}
                                                />
                                                {scope.label}
                                            </span>
                                            <span className="block text-sm text-muted-foreground">
                                                {scope.description}
                                            </span>
                                        </span>
                                    </button>
                                </li>
                            );
                        })}
                    </ul>

                    <FieldError message={errors?.scopes} />
                </motion.fieldset>

                <motion.p
                    variants={fadeUp}
                    className="text-sm text-pretty text-muted-foreground"
                >
                    It can never do more than your own role allows, and you can
                    disconnect it at any time under Settings, Connected apps.
                </motion.p>
            </form>

            <motion.div variants={fadeUp} className="flex flex-col gap-2">
                <PillButton
                    type="submit"
                    form="allow-form"
                    disabled={!canAllow}
                    data-test="consent-allow"
                >
                    Allow {app.name}
                </PillButton>

                <form method="post" action={action}>
                    <input type="hidden" name="_token" value={csrfToken} />
                    <input type="hidden" name="_method" value="DELETE" />
                    <input type="hidden" name="auth_token" value={authToken} />
                    <Button
                        type="submit"
                        variant="ghost"
                        size="lg"
                        className="w-full"
                        data-test="consent-cancel"
                    >
                        Cancel
                    </Button>
                </form>
            </motion.div>
        </>
    );
}

Authorize.layout = {
    title: 'Connect an',
    accent: 'app',
    description:
        'An AI agent or app is asking to use Zenister as you. Choose where it may work and what it may do.',
};
