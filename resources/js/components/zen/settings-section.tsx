import type { ReactNode } from 'react';
import { Panel } from '@/components/zen/panel';
import { fadeUpStagger } from '@/lib/motion';
import { cn } from '@/lib/utils';

type Props = {
    title: string;
    description?: ReactNode;
    /** A button shown beside the heading. */
    action?: ReactNode;
    /** `danger` marks sections where something is deleted for good. */
    tone?: 'default' | 'danger';
    className?: string;
    children?: ReactNode;
};

/** One titled panel on a settings screen. Its form rows stagger in after the panel. */
export function SettingsSection({
    title,
    description,
    action,
    tone = 'default',
    className,
    children,
}: Props) {
    return (
        <Panel
            variants={fadeUpStagger}
            className={cn(
                'rounded-[22px] p-5 sm:p-7',
                tone === 'danger' && 'border-bad/30',
                className,
            )}
        >
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                <div className="min-w-0 flex-1 basis-64">
                    <h2
                        className={cn(
                            'font-display text-[22px] leading-tight font-extrabold tracking-[-0.02em]',
                            tone === 'danger' && 'text-bad',
                        )}
                    >
                        {title}
                    </h2>
                    {description && (
                        <p className="mt-1.5 max-w-[60ch] text-[15px] text-pretty text-muted-foreground">
                            {description}
                        </p>
                    )}
                </div>
                {action}
            </div>
            {children && <div className="mt-6 grid gap-5">{children}</div>}
        </Panel>
    );
}

/** A row in a list inside a settings section (a member, a workspace, a passkey). */
export function SettingsRow({
    className,
    children,
    ...props
}: React.ComponentProps<'div'>) {
    return (
        <div
            className={cn(
                'flex flex-col gap-3 rounded-2xl border border-white/10 bg-panel-2 p-4 sm:flex-row sm:items-center sm:justify-between',
                className,
            )}
            {...props}
        >
            {children}
        </div>
    );
}
