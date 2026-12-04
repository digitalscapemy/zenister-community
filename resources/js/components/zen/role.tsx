import { Check } from 'lucide-react';
import { cn } from '@/lib/utils';
import type { RoleOption, TeamRole } from '@/types';

const roleColor: Record<TeamRole, string> = {
    owner: 'var(--color-plan)',
    admin: 'var(--color-flows)',
    editor: 'var(--color-channels)',
    contributor: 'var(--color-insights)',
    viewer: 'var(--color-muted-foreground)',
};

/** Role chip: a coloured dot plus the role name, so colour is never the only signal. */
export function RoleBadge({
    role,
    label,
    className,
}: {
    role: TeamRole;
    label: string;
    className?: string;
}) {
    return (
        <span
            data-test="role-badge"
            className={cn(
                'inline-flex h-8 shrink-0 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-3 text-sm font-medium',
                className,
            )}
        >
            <span
                aria-hidden
                className="size-2 rounded-full"
                style={{ background: roleColor[role] }}
            />
            {label}
        </span>
    );
}

type RolePickerProps = {
    roles: RoleOption[];
    value: TeamRole;
    onChange: (role: TeamRole) => void;
    /** `id` of the element that labels the group. */
    labelledBy: string;
};

/** Choose one role from big option cards, each with a sentence saying what it can do. */
export function RolePicker({
    roles,
    value,
    onChange,
    labelledBy,
}: RolePickerProps) {
    return (
        <div
            role="radiogroup"
            aria-labelledby={labelledBy}
            className="grid gap-2"
        >
            {roles.map((role) => {
                const selected = role.value === value;

                return (
                    <button
                        key={role.value}
                        type="button"
                        role="radio"
                        aria-checked={selected}
                        data-test="role-option"
                        data-role={role.value}
                        onClick={() => onChange(role.value)}
                        className={cn(
                            'flex items-center gap-3 rounded-2xl border bg-panel-2 px-4 py-3 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            selected
                                ? 'border-primary'
                                : 'border-white/10 hover:border-white/25',
                        )}
                    >
                        <span className="min-w-0 flex-1">
                            <span className="flex items-center gap-2 text-[15px] font-semibold">
                                <span
                                    aria-hidden
                                    className="size-2 rounded-full"
                                    style={{
                                        background: roleColor[role.value],
                                    }}
                                />
                                {role.label}
                            </span>
                            <span className="mt-0.5 block text-sm text-muted-foreground">
                                {role.description}
                            </span>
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
                                <Check className="size-4" strokeWidth={3} />
                            )}
                        </span>
                    </button>
                );
            })}
        </div>
    );
}
