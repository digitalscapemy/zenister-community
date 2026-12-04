import type { ReactNode } from 'react';
import { Panel } from '@/components/zen/panel';

type Props = {
    title: string;
    children: ReactNode;
    action?: ReactNode;
};

/** Empty state: says what will appear here and how to get started. */
export function EmptyState({ title, children, action }: Props) {
    return (
        <Panel className="flex flex-col items-start gap-3 p-7">
            <h2 className="font-display text-2xl leading-tight font-extrabold tracking-[-0.02em]">
                {title}
            </h2>
            <p className="max-w-[60ch] text-[15px] text-muted-foreground">
                {children}
            </p>
            {action && <div className="mt-2">{action}</div>}
        </Panel>
    );
}
