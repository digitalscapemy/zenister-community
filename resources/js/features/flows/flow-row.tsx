import {
    Copy,
    FlaskConical,
    History,
    MoreHorizontal,
    Pencil,
    Trash2,
} from 'lucide-react';
import { motion } from 'motion/react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Panel } from '@/components/zen/panel';
import { timeAgo } from '@/features/channels/status';
import {
    RUN_LABELS,
    flowState,
    flowSummary,
    toneText,
} from '@/features/flows/summary';
import type { Flow, FlowChannel, FlowSource } from '@/features/flows/types';
import { cn } from '@/lib/utils';

export type FlowRowAction =
    | 'edit'
    | 'runs'
    | 'test'
    | 'toggle'
    | 'duplicate'
    | 'delete';

type Props = {
    flow: Flow;
    sources: FlowSource[];
    channels: FlowChannel[];
    canManage: boolean;
    /** False when the flow cannot be switched on: the Inbox it needs is missing. */
    inboxAvailable: boolean;
    /** Why the Inbox is missing, in a sentence. */
    inboxRefusal?: string | null;
    /** Where the plan is changed, when the plan is the reason. */
    upgradeUrl?: string | null;
    now: number;
    busy: boolean;
    onAction: (action: FlowRowAction, flow: Flow) => void;
};

/** One flow in the list: what it does, its switch, its last run and how often it ran. */
export function FlowRow({
    flow,
    sources,
    channels,
    canManage,
    inboxAvailable,
    inboxRefusal = null,
    upgradeUrl = null,
    now,
    busy,
    onAction,
}: Props) {
    const state = flowState(flow);
    const on = flow.status === 'active';
    const blocked = !on && flow.needs_inbox && !inboxAvailable;
    const last = flow.last_run_status ? RUN_LABELS[flow.last_run_status] : null;

    return (
        <Panel
            layout="position"
            data-test="flow-row"
            data-status={flow.status}
            className={cn(
                'grid gap-4 rounded-[22px] p-5 sm:p-6',
                flow.status === 'errored' && 'border-bad/40',
            )}
        >
            <div className="flex flex-wrap items-start gap-x-4 gap-y-3">
                <button
                    type="button"
                    role="switch"
                    aria-checked={on}
                    aria-label={`${flow.name}: ${on ? 'on' : 'off'}`}
                    data-test="flow-toggle"
                    disabled={!canManage || busy || blocked}
                    title={
                        blocked
                            ? (inboxRefusal ??
                              'Needs the Inbox, which is not available yet')
                            : undefined
                    }
                    onClick={() => onAction('toggle', flow)}
                    className={cn(
                        'mt-1 flex h-9 w-16 shrink-0 items-center rounded-full p-1 transition-colors outline-none focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-2 focus-visible:ring-offset-background disabled:opacity-50',
                        on
                            ? 'justify-end bg-(--c)'
                            : 'justify-start bg-white/15',
                    )}
                >
                    <motion.span
                        layout
                        transition={{
                            type: 'spring',
                            stiffness: 500,
                            damping: 34,
                        }}
                        className="size-7 rounded-full bg-white"
                    />
                </button>

                <div className="min-w-0 flex-1 basis-72">
                    <h2 className="font-display text-[22px] leading-tight font-extrabold tracking-[-0.02em]">
                        {canManage ? (
                            <button
                                type="button"
                                data-test="flow-open"
                                onClick={() => onAction('edit', flow)}
                                className="rounded-md text-left outline-none hover:text-(--c) focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                {flow.name}
                            </button>
                        ) : (
                            flow.name
                        )}
                    </h2>
                    <p className="mt-1 text-[15px] text-muted-foreground">
                        {flowSummary(flow, { sources, channels })}
                    </p>
                </div>

                <div className="flex items-center gap-2">
                    <Button
                        variant="secondary"
                        data-test="flow-runs-open"
                        onClick={() => onAction('runs', flow)}
                    >
                        <History /> Runs
                    </Button>
                    {canManage && (
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="outline"
                                    size="icon"
                                    data-test="flow-menu"
                                    aria-label={`More actions for ${flow.name}`}
                                >
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="w-56 rounded-[20px] border-white/10 p-2"
                            >
                                <MenuItem
                                    test="flow-edit"
                                    onSelect={() => onAction('edit', flow)}
                                >
                                    <Pencil /> Edit
                                </MenuItem>
                                <MenuItem
                                    test="flow-test"
                                    onSelect={() => onAction('test', flow)}
                                >
                                    <FlaskConical /> Test run
                                </MenuItem>
                                <MenuItem
                                    test="flow-duplicate"
                                    onSelect={() => onAction('duplicate', flow)}
                                >
                                    <Copy /> Duplicate
                                </MenuItem>
                                <DropdownMenuSeparator className="bg-white/10" />
                                <MenuItem
                                    test="flow-delete"
                                    className="text-bad focus:text-bad"
                                    onSelect={() => onAction('delete', flow)}
                                >
                                    <Trash2 /> Delete
                                </MenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            </div>

            {(state.detail || blocked) && (
                <p
                    role={state.tone === 'bad' ? 'alert' : 'status'}
                    className={cn(
                        'rounded-2xl border px-4 py-3 text-[15px] font-medium',
                        state.tone === 'bad'
                            ? 'border-bad/30 bg-bad/10 text-bad'
                            : 'border-warn/30 bg-warn/10 text-warn',
                    )}
                >
                    {state.detail ??
                        `${inboxRefusal ?? 'This needs the Inbox, which is not available yet.'} It stays off until then.`}
                    {!state.detail && upgradeUrl && inboxRefusal && (
                        <>
                            {' '}
                            <a
                                href={upgradeUrl}
                                data-test="flow-see-plans"
                                className="font-semibold underline underline-offset-4 outline-none hover:no-underline focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                See plans
                            </a>
                        </>
                    )}
                    {state.tone === 'bad' &&
                        canManage &&
                        ' Check its runs, then switch it back on.'}
                </p>
            )}

            <dl className="flex flex-wrap gap-x-8 gap-y-2 border-t border-white/10 pt-4 text-[15px]">
                <Fact label="Status">
                    <span className={toneText[state.tone]}>{state.label}</span>
                </Fact>
                <Fact label="Last run">
                    {flow.last_run_at && last ? (
                        <>
                            <span className={toneText[last.tone]}>
                                {last.label}
                            </span>{' '}
                            <span className="text-muted-foreground">
                                {timeAgo(flow.last_run_at, now)}
                            </span>
                        </>
                    ) : (
                        <span className="text-muted-foreground">Never</span>
                    )}
                </Fact>
                {flow.acts_as && (
                    <Fact label="Acts as">
                        <span data-test="flow-acts-as">
                            {flow.acts_as.name}
                        </span>
                        {flow.acts_as.stand_in && (
                            <span
                                className="ml-1.5 font-medium text-warn"
                                title="The member this flow acted as left the workspace or may no longer manage flows, so the owner stands in."
                            >
                                standing in
                            </span>
                        )}
                    </Fact>
                )}
                <Fact label="Last 7 days">
                    {flow.runs_this_week}{' '}
                    {flow.runs_this_week === 1 ? 'run' : 'runs'}
                </Fact>
                <Fact label="All time">
                    {flow.run_count} {flow.run_count === 1 ? 'run' : 'runs'}
                </Fact>
            </dl>
        </Panel>
    );
}

function Fact({
    label,
    children,
}: {
    label: string;
    children: React.ReactNode;
}) {
    return (
        <div className="grid gap-0.5">
            <dt className="text-[13px] font-semibold tracking-wide text-muted-foreground uppercase">
                {label}
            </dt>
            <dd className="font-semibold">{children}</dd>
        </div>
    );
}

function MenuItem({
    test,
    className,
    onSelect,
    children,
}: {
    test: string;
    className?: string;
    onSelect: () => void;
    children: React.ReactNode;
}) {
    return (
        <DropdownMenuItem
            data-test={test}
            className={cn(
                'cursor-pointer gap-2.5 rounded-xl px-3 py-2.5 text-[15px] font-semibold',
                className,
            )}
            onSelect={onSelect}
        >
            {children}
        </DropdownMenuItem>
    );
}
