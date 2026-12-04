import { useForm } from '@inertiajs/react';
import { Check, ChevronDown } from 'lucide-react';
import type { FormEvent } from 'react';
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
import { FieldError, ZenInput, fieldClass } from '@/components/zen/form';
import type { ApiKeyMode, ApiScopeOption } from '@/features/api-keys/types';
import { cn } from '@/lib/utils';
import { store } from '@/routes/api-keys';

type Props = {
    open: boolean;
    /** The slug of the workspace the key is for. */
    workspace: string;
    scopes: ApiScopeOption[];
    onClose: () => void;
};

const modes: { value: ApiKeyMode; label: string; description: string }[] = [
    {
        value: 'live',
        label: 'Live',
        description: 'Works on real posts and really publishes to channels.',
    },
    {
        value: 'test',
        label: 'Test',
        description:
            'For trying things out. Publishing is simulated and nothing reaches a channel.',
    },
];

const lifetimes = [
    { value: '', label: 'Never expires' },
    { value: '30', label: 'Expires in 30 days' },
    { value: '90', label: 'Expires in 90 days' },
    { value: '365', label: 'Expires in 1 year' },
];

/** Name a key, pick its mode and what it may do. */
export function CreateKeyDialog({ open, workspace, scopes, onClose }: Props) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-xl">
                {open && (
                    <CreateKeyForm
                        workspace={workspace}
                        scopes={scopes}
                        onClose={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function CreateKeyForm({ workspace, scopes, onClose }: Omit<Props, 'open'>) {
    const form = useForm<{
        name: string;
        mode: ApiKeyMode;
        scopes: string[];
        expires_in_days: string;
    }>({
        name: '',
        mode: 'live',
        scopes: [],
        expires_in_days: '',
    });

    const everything = form.data.scopes.length === scopes.length;

    const toggle = (value: string) => {
        form.setData(
            'scopes',
            form.data.scopes.includes(value)
                ? form.data.scopes.filter((scope) => scope !== value)
                : [...form.data.scopes, value],
        );
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        form.transform((data) => ({
            ...data,
            expires_in_days: data.expires_in_days || null,
        }));

        form.post(store(workspace).url, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-6">
            <DialogHeader>
                <DialogTitle>Create an API key</DialogTitle>
                <DialogDescription>
                    The key acts as you. It can never do more than your own role
                    allows, and only what you tick below.
                </DialogDescription>
            </DialogHeader>

            <div className="grid gap-2">
                <Label htmlFor="api-key-name" className="text-[15px]">
                    Name
                </Label>
                <ZenInput
                    id="api-key-name"
                    name="name"
                    data-test="api-key-name"
                    value={form.data.name}
                    onChange={(event) =>
                        form.setData('name', event.target.value)
                    }
                    placeholder="Production server"
                    autoComplete="off"
                    maxLength={100}
                    aria-invalid={Boolean(form.errors.name)}
                    required
                />
                <FieldError message={form.errors.name} />
            </div>

            <div className="grid gap-2">
                <p id="api-key-mode-label" className="text-[15px] font-medium">
                    Mode
                </p>
                <div
                    role="radiogroup"
                    aria-labelledby="api-key-mode-label"
                    className="grid gap-2 sm:grid-cols-2"
                >
                    {modes.map((mode) => {
                        const selected = form.data.mode === mode.value;

                        return (
                            <button
                                key={mode.value}
                                type="button"
                                role="radio"
                                aria-checked={selected}
                                data-test="api-key-mode"
                                data-mode={mode.value}
                                onClick={() => form.setData('mode', mode.value)}
                                className={cn(
                                    'flex flex-col gap-1 rounded-2xl border bg-panel-2 px-4 py-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    selected
                                        ? 'border-primary'
                                        : 'border-white/10 hover:border-white/25',
                                )}
                            >
                                <span className="flex items-center gap-2 text-[15px] font-semibold">
                                    <span
                                        aria-hidden
                                        className={cn(
                                            'size-2 rounded-full',
                                            mode.value === 'live'
                                                ? 'bg-ok'
                                                : 'bg-warn',
                                        )}
                                    />
                                    {mode.label}
                                </span>
                                <span className="text-sm text-pretty text-muted-foreground">
                                    {mode.description}
                                </span>
                            </button>
                        );
                    })}
                </div>
                <FieldError message={form.errors.mode} />
            </div>

            <div className="grid gap-2">
                <div className="flex items-center justify-between gap-3">
                    <p
                        id="api-key-scopes-label"
                        className="text-[15px] font-medium"
                    >
                        What this key may do
                    </p>
                    <button
                        type="button"
                        data-test="api-key-scopes-all"
                        onClick={() =>
                            form.setData(
                                'scopes',
                                everything
                                    ? []
                                    : scopes.map((scope) => scope.value),
                            )
                        }
                        className="rounded-sm text-sm font-semibold text-primary outline-none hover:underline focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        {everything ? 'Clear all' : 'Select all'}
                    </button>
                </div>
                <div
                    role="group"
                    aria-labelledby="api-key-scopes-label"
                    className="grid max-h-[18.5rem] gap-2 overflow-y-auto pr-1"
                >
                    {scopes.map((scope) => {
                        const selected = form.data.scopes.includes(scope.value);

                        return (
                            <button
                                key={scope.value}
                                type="button"
                                role="checkbox"
                                aria-checked={selected}
                                data-test="api-key-scope"
                                data-scope={scope.value}
                                onClick={() => toggle(scope.value)}
                                className={cn(
                                    'flex items-center gap-3 rounded-2xl border bg-panel-2 px-4 py-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                    selected
                                        ? 'border-primary'
                                        : 'border-white/10 hover:border-white/25',
                                )}
                            >
                                <span
                                    aria-hidden
                                    className={cn(
                                        'grid size-5 shrink-0 place-items-center rounded-md border transition-colors',
                                        selected
                                            ? 'border-primary bg-primary text-primary-foreground'
                                            : 'border-white/25',
                                    )}
                                >
                                    {selected && <Check className="size-3.5" />}
                                </span>
                                <span className="min-w-0 flex-1">
                                    <span className="flex flex-wrap items-baseline gap-x-2">
                                        <span className="text-[15px] font-semibold">
                                            {scope.label}
                                        </span>
                                        <span className="font-mono text-xs text-muted-foreground">
                                            {scope.value}
                                        </span>
                                    </span>
                                    <span className="block text-sm text-pretty text-muted-foreground">
                                        {scope.description}
                                    </span>
                                </span>
                            </button>
                        );
                    })}
                </div>
                <FieldError message={form.errors.scopes} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="api-key-expiry" className="text-[15px]">
                    Lifetime
                </Label>
                <div className="relative">
                    <select
                        id="api-key-expiry"
                        name="expires_in_days"
                        data-test="api-key-expiry"
                        value={form.data.expires_in_days}
                        onChange={(event) =>
                            form.setData('expires_in_days', event.target.value)
                        }
                        className={cn(
                            fieldClass,
                            'w-full appearance-none border pr-11 outline-none',
                        )}
                    >
                        {lifetimes.map((lifetime) => (
                            <option key={lifetime.value} value={lifetime.value}>
                                {lifetime.label}
                            </option>
                        ))}
                    </select>
                    <ChevronDown className="pointer-events-none absolute top-1/2 right-4 size-4 -translate-y-1/2 text-muted-foreground" />
                </div>
                <FieldError message={form.errors.expires_in_days} />
            </div>

            <DialogFooter>
                <DialogClose asChild>
                    <Button type="button" variant="secondary">
                        Cancel
                    </Button>
                </DialogClose>
                <Button
                    type="submit"
                    data-test="api-key-submit"
                    disabled={form.processing || form.data.scopes.length === 0}
                >
                    Create key
                </Button>
            </DialogFooter>
        </form>
    );
}
