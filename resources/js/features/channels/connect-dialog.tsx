import { router, useForm } from '@inertiajs/react';
import { ArrowRight, Check, Copy, ExternalLink } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import ConnectController from '@/actions/App/Http/Controllers/Channels/ConnectController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    FieldError,
    focusRing,
    ZenInput,
    ZenPasswordInput,
} from '@/components/zen/form';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { Label } from '@/components/ui/label';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';
import type { Channel, ConnectorPlatform, PendingCode } from '@/types';

type Props = {
    /** The platform being connected; `null` closes the dialog. */
    platform: ConnectorPlatform | null;
    /** Set when an existing channel is being reconnected. */
    reconnect: Channel | null;
    pendingCode: PendingCode | null;
    workspace: string;
    onClose: () => void;
};

/** The connect step for one platform: a sign-in redirect, a form, or a one-time code. */
export function ConnectDialog({
    platform,
    reconnect,
    pendingCode,
    workspace,
    onClose,
}: Props) {
    return (
        <Dialog
            open={platform !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent>
                {platform && (
                    <ConnectBody
                        key={`${platform.platform}:${reconnect?.id ?? 'new'}`}
                        platform={platform}
                        reconnect={reconnect}
                        pendingCode={
                            pendingCode?.platform === platform.platform
                                ? pendingCode
                                : null
                        }
                        workspace={workspace}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

type BodyProps = Omit<Props, 'platform'> & { platform: ConnectorPlatform };

function ConnectBody({
    platform,
    reconnect,
    pendingCode,
    workspace,
    onClose,
}: BodyProps) {
    const args = { current_team: workspace, platform: platform.platform };
    const isCode = platform.auth === 'bot_code';
    const isRedirect =
        platform.auth === 'oauth2' ||
        platform.auth === 'oauth2_pkce' ||
        platform.auth === 'instance_oauth';

    const form = useForm<Record<string, string>>(
        Object.fromEntries(
            platform.connect_fields.map((field) => [field.name, '']),
        ),
    );

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            ...(reconnect ? { channel: reconnect.id } : {}),
        }));

        form.post(ConnectController.store(args).url, {
            preserveScroll: true,
            // A code flow stays open to show the code; a redirect leaves the page.
            onSuccess: () => !isCode && onClose(),
        });
    };

    const formError = form.errors.connect ?? form.errors.entitlement;

    return (
        <div className="grid gap-6">
            <DialogHeader>
                <div className="mb-1 flex items-center gap-3">
                    <PlatformIcon platform={platform.platform} size="lg" />
                </div>
                <DialogTitle>
                    {reconnect
                        ? `Reconnect ${reconnect.name}`
                        : `Connect ${platform.name}`}
                </DialogTitle>
                <DialogDescription>
                    {platform.connect_help ??
                        `You will sign in on ${platform.name} and choose what Zenister may do. Then you come straight back here.`}
                </DialogDescription>
            </DialogHeader>

            {isCode && pendingCode ? (
                <CodeSteps
                    platform={platform}
                    pendingCode={pendingCode}
                    workspace={workspace}
                    onClose={onClose}
                />
            ) : (
                <form onSubmit={submit} className="grid gap-5" noValidate>
                    {platform.connect_fields.map((field, index) => {
                        const id = `connect-${field.name}`;
                        const error = form.errors[field.name];
                        const common = {
                            id,
                            name: field.name,
                            value: form.data[field.name] ?? '',
                            onChange: (
                                event: React.ChangeEvent<HTMLInputElement>,
                            ) => form.setData(field.name, event.target.value),
                            placeholder: field.placeholder ?? undefined,
                            required: field.required,
                            autoFocus: index === 0,
                            'aria-invalid': Boolean(error),
                            'aria-describedby': field.help
                                ? `${id}-help`
                                : undefined,
                        };

                        return (
                            <div key={field.name} className="grid gap-2">
                                <Label htmlFor={id} className="text-[15px]">
                                    {field.label}
                                    {!field.required && (
                                        <span className="font-normal text-muted-foreground">
                                            {' '}
                                            (optional)
                                        </span>
                                    )}
                                </Label>
                                {field.type === 'password' ? (
                                    <ZenPasswordInput
                                        {...common}
                                        autoComplete="off"
                                    />
                                ) : (
                                    <ZenInput
                                        {...common}
                                        type="text"
                                        inputMode={
                                            field.type === 'url'
                                                ? 'url'
                                                : undefined
                                        }
                                        autoComplete="off"
                                        autoCapitalize="none"
                                        spellCheck={false}
                                    />
                                )}
                                {field.help && (
                                    <p
                                        id={`${id}-help`}
                                        className="text-sm text-pretty text-muted-foreground"
                                    >
                                        {field.help}
                                    </p>
                                )}
                                <FieldError message={error} />
                            </div>
                        );
                    })}

                    {platform.help_url && (
                        <a
                            href={platform.help_url}
                            target="_blank"
                            rel="noreferrer noopener"
                            className={cn(
                                'inline-flex items-center gap-1.5 self-start text-sm font-medium text-foreground underline underline-offset-4',
                                focusRing,
                            )}
                        >
                            Where do I find this?
                            <ExternalLink className="size-3.5" />
                        </a>
                    )}

                    {!platform.can_publish && (
                        <p className="rounded-2xl border border-white/10 bg-panel-2 px-4 py-3 text-sm text-pretty text-muted-foreground">
                            You can connect {platform.name} now. Publishing to
                            it is still being built, so posts will not go out to
                            it yet.
                        </p>
                    )}

                    <FieldError message={formError} />

                    <Button
                        type="submit"
                        size="lg"
                        disabled={form.processing}
                        data-test="connect-submit"
                        className="w-full"
                    >
                        {submitLabel(
                            platform,
                            isCode,
                            isRedirect,
                            form.processing,
                        )}
                        {isRedirect && !form.processing && <ArrowRight />}
                    </Button>
                </form>
            )}
        </div>
    );
}

function submitLabel(
    platform: ConnectorPlatform,
    isCode: boolean,
    isRedirect: boolean,
    processing: boolean,
): string {
    if (isCode) {
        return processing ? 'Getting a code' : 'Get my one-time code';
    }

    if (isRedirect) {
        return processing
            ? `Opening ${platform.name}`
            : `Continue to ${platform.name}`;
    }

    return processing ? 'Checking' : 'Connect';
}

type CodeProps = {
    platform: ConnectorPlatform;
    pendingCode: PendingCode;
    workspace: string;
    onClose: () => void;
};

/** The three steps of a code flow (Telegram): add the bot, post the code, check. */
function CodeSteps({ platform, pendingCode, workspace, onClose }: CodeProps) {
    const args = { current_team: workspace, platform: platform.platform };
    const verify = useForm<Record<string, string>>({});
    const [copied, copy] = useClipboard();
    const [restarting, setRestarting] = useState(false);
    const bot = pendingCode.details.bot_username;
    const command = `/connect ${pendingCode.code}`;
    const until = new Intl.DateTimeFormat('en-GB', {
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(pendingCode.expiresAt));

    const steps = [
        <>
            Add{' '}
            {bot ? (
                <a
                    href={`https://t.me/${bot}`}
                    target="_blank"
                    rel="noreferrer noopener"
                    className={cn(
                        'font-semibold text-foreground underline underline-offset-4',
                        focusRing,
                    )}
                >
                    @{bot}
                </a>
            ) : (
                'the Zenister bot'
            )}{' '}
            to your channel or group as an <b>administrator</b> that may post
            messages.
        </>,
        <>
            Post this message in that channel or group. Zenister removes it once
            it has been seen.
        </>,
        <>Come back here and check.</>,
    ];

    return (
        <div className="grid gap-5">
            <ol className="grid gap-4">
                {steps.map((step, index) => (
                    <li key={index} className="flex gap-3">
                        <span className="grid size-7 shrink-0 place-items-center rounded-full bg-white/10 text-xs font-semibold">
                            {index + 1}
                        </span>
                        <div className="min-w-0 flex-1 pt-0.5 text-[15px] text-pretty text-muted-foreground">
                            {step}
                            {index === 1 && (
                                <div className="mt-3 flex items-center gap-2 rounded-2xl border border-white/10 bg-panel-2 p-2 pl-4">
                                    <code
                                        data-test="connect-code"
                                        className="min-w-0 flex-1 truncate font-mono text-lg font-semibold tracking-wide text-foreground"
                                    >
                                        {command}
                                    </code>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => copy(command)}
                                    >
                                        {copied === command ? (
                                            <Check />
                                        ) : (
                                            <Copy />
                                        )}
                                        {copied === command ? 'Copied' : 'Copy'}
                                    </Button>
                                </div>
                            )}
                        </div>
                    </li>
                ))}
            </ol>

            <p className="text-sm text-muted-foreground">
                The code works until {until}.
            </p>

            <FieldError message={verify.errors.code ?? verify.errors.connect} />

            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <Button
                    type="button"
                    variant="secondary"
                    disabled={restarting || verify.processing}
                    onClick={() => {
                        setRestarting(true);
                        router.delete(ConnectController.cancel(args).url, {
                            preserveScroll: true,
                            onFinish: () => setRestarting(false),
                        });
                    }}
                >
                    Start over
                </Button>
                <Button
                    type="button"
                    disabled={verify.processing}
                    data-test="connect-verify"
                    onClick={() =>
                        verify.post(ConnectController.verify(args).url, {
                            preserveScroll: true,
                            onSuccess: onClose,
                        })
                    }
                >
                    {verify.processing ? 'Checking' : 'I posted it, check now'}
                </Button>
            </div>
        </div>
    );
}
