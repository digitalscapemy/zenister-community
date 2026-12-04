import { Head, Link, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    ChevronLeft,
    CircleAlert,
    Ellipsis,
    Plus,
    RefreshCw,
    Rows3,
    Send,
    Trash2,
    Upload,
    X,
} from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useCallback, useMemo, useRef, useState } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import BatchPageController from '@/actions/App/Http/Controllers/Posts/BatchPageController';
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
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { BatchGrid } from '@/features/batch/batch-grid';
import { ChannelDefaultsButton } from '@/features/batch/channel-defaults';
import { ChannelSelect } from '@/features/batch/channel-select';
import { ColumnGuide, FileDrop, PasteBox } from '@/features/batch/import-box';
import { RowDialog } from '@/features/batch/row-dialog';
import {
    FILTERS,
    isOpen,
    matchesFilter,
    readyRange,
} from '@/features/batch/rows';
import type { RowFilter } from '@/features/batch/rows';
import { useBatch } from '@/features/batch/use-batch';
import { menuItem } from '@/features/posts/post-actions';
import { dayRange, monthYear, timezoneLabel } from '@/features/posts/time';
import { ease, fadeUp, lift, spring, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { plan } from '@/routes';
import { show as billing } from '@/routes/billing';
import type { Batch, BatchColumn } from '@/types';

type Props = {
    /** The batch being worked on; `null` before one is started. */
    batchId: string | null;
    /** The workspace's IANA timezone. */
    timezone: string;
    /** The columns of the CSV template. */
    columns: BatchColumn[];
};

const count = (value: number) => value.toLocaleString('en');

const rowsWord = (value: number) => (value === 1 ? 'row' : 'rows');

/** Every IANA timezone the browser knows, with the one in use always among them. */
function timezones(current: string): string[] {
    const intl = Intl as typeof Intl & {
        supportedValuesOf?: (key: string) => string[];
    };
    const known = intl.supportedValuesOf?.('timeZone') ?? [];

    return known.includes(current) ? known : [current, ...known];
}

export default function BatchPage({ batchId, timezone, columns }: Props) {
    const { currentTeam } = usePage().props;
    const workspace = currentTeam?.slug ?? '';

    const controller = useBatch({ workspace, batchId });
    const { data, batch, rows, acting } = controller;

    const [filter, setFilter] = useState<RowFilter>('all');
    const [selected, setSelected] = useState<Set<string>>(new Set());
    const [opened, setOpened] = useState<string | null>(null);
    const [dialog, setDialog] = useState<
        'schedule' | 'delete' | 'add' | 'remove-rows' | null
    >(null);
    const anchor = useRef<string | null>(null);

    const shown = useMemo(
        () => rows.filter((row) => matchesFilter(row, filter)),
        [rows, filter],
    );

    const onSelect = useCallback(
        (id: string, checked: boolean, range: boolean) => {
            setSelected((current) => {
                const next = new Set(current);
                const list = shown;
                const from = list.findIndex((row) => row.id === anchor.current);
                const to = list.findIndex((row) => row.id === id);

                if (range && from !== -1 && to !== -1) {
                    for (const row of list.slice(
                        Math.min(from, to),
                        Math.max(from, to) + 1,
                    )) {
                        if (isOpen(row)) {
                            next.add(row.id);
                        }
                    }
                } else if (checked) {
                    next.add(id);
                } else {
                    next.delete(id);
                }

                anchor.current = id;

                return next;
            });
        },
        [shown],
    );

    const onSelectAll = useCallback(
        (checked: boolean) => {
            setSelected(
                checked
                    ? new Set(shown.filter(isOpen).map((row) => row.id))
                    : new Set(),
            );
        },
        [shown],
    );

    const title = batch?.name ?? (batch ? 'Batch' : 'New batch');

    if (controller.loadError) {
        return (
            <Shell>
                <Head title="Batch" />
                <div className="m-auto grid max-w-md justify-items-start gap-4 rounded-[22px] border border-white/10 bg-panel/85 p-7 backdrop-blur-xl">
                    <h1 className="font-display text-3xl leading-none font-extrabold tracking-[-0.03em]">
                        The batch did not open
                    </h1>
                    <p
                        role="alert"
                        className="text-[15px] text-pretty text-muted-foreground"
                    >
                        {controller.loadError}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={controller.retryLoad}>
                            <RefreshCw />
                            Try again
                        </Button>
                        <Button asChild variant="secondary">
                            <Link href={plan().url}>Back to Plan</Link>
                        </Button>
                    </div>
                </div>
            </Shell>
        );
    }

    if (!data || (batchId !== null && batch === null)) {
        return (
            <Shell>
                <Head title="Batch" />
                <div className="m-auto grid justify-items-center gap-3 text-muted-foreground">
                    <Spinner className="size-7" />
                    <span>Opening the batch</span>
                </div>
            </Shell>
        );
    }

    if (!batch) {
        return (
            <Shell>
                <Head title="New batch" />
                <Start
                    workspace={workspace}
                    columns={columns}
                    busy={acting === 'import'}
                    recent={controller.recent}
                    canDraft={data.can.draft}
                    onImport={(csv, source) =>
                        void controller.start({ csv, source, timezone })
                    }
                    onEmpty={() =>
                        void controller.start({
                            blank: 5,
                            source: 'grid',
                            timezone,
                        })
                    }
                />
            </Shell>
        );
    }

    const running = batch.status === 'scheduling';
    const editable = batch.can.edit && !running;
    const toFix = batch.counts.invalid + batch.counts.failed;
    const ready = batch.counts.valid + batch.counts.queued;
    const range = readyRange(rows);
    const over = (batch.quota ?? []).filter((month) => month.over > 0);
    const openedRow = opened ? rows.find((row) => row.id === opened) : null;
    const chosen = [...selected].filter((id) =>
        rows.some((row) => row.id === id && isOpen(row)),
    );
    const resumable =
        batch.status === 'failed' || (running && batch.progress?.stalled);

    const countFor = (key: RowFilter) =>
        key === 'all'
            ? batch.counts.total
            : key === 'fix'
              ? toFix
              : key === 'ready'
                ? ready
                : batch.counts.scheduled;

    return (
        <Shell>
            <Head title={title} />

            <header className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 pt-3.5 sm:px-5">
                <Button asChild size="sm" variant="secondary">
                    <Link href={plan().url} data-test="batch-close">
                        <ChevronLeft />
                        Plan
                    </Link>
                </Button>
                <input
                    key={batch.name ?? ''}
                    type="text"
                    defaultValue={batch.name ?? ''}
                    readOnly={!editable}
                    maxLength={120}
                    aria-label="Batch name"
                    data-test="batch-name"
                    placeholder="Name this batch"
                    onBlur={(event) => {
                        const name = event.currentTarget.value.trim();

                        if (editable && name !== (batch.name ?? '')) {
                            void controller.setDefaults({ name });
                        }
                    }}
                    onKeyDown={(event) =>
                        event.key === 'Enter' && event.currentTarget.blur()
                    }
                    className="h-10 w-64 max-w-full min-w-0 rounded-xl border border-transparent bg-transparent px-2 font-display text-xl font-extrabold tracking-[-0.02em] outline-none placeholder:text-muted-foreground/60 hover:border-white/10 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
                />

                <div className="ml-auto flex flex-wrap items-center gap-2">
                    <div className="w-56">
                        <ChannelSelect
                            channels={data.channels}
                            value={batch.default_channel_ids}
                            onChange={(ids) =>
                                void controller.setDefaults({
                                    channel_ids: ids,
                                })
                            }
                            placeholder="Default channels"
                            label="Default channels: where a row goes that names none"
                            disabled={!editable || acting === 'defaults'}
                            size="field"
                            test="batch-default-channels"
                        />
                    </div>
                    <ChannelDefaultsButton
                        workspace={workspace}
                        batch={batch}
                        rows={rows}
                        channels={data.channels}
                        disabled={!editable}
                        saving={acting === 'defaults'}
                        onSave={(defaults) =>
                            controller.setDefaults({
                                channel_options: defaults,
                            })
                        }
                    />
                    <select
                        value={batch.timezone}
                        disabled={!editable || acting === 'defaults'}
                        aria-label="Timezone the days and times are in"
                        data-test="batch-timezone"
                        onChange={(event) =>
                            void controller.setDefaults({
                                timezone: event.target.value,
                            })
                        }
                        className="h-11 max-w-60 rounded-full border border-white/10 bg-panel-2 px-4 text-[15px] font-semibold outline-none hover:bg-accent focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60"
                    >
                        {timezones(batch.timezone).map((zone) => (
                            <option key={zone} value={zone}>
                                {zone === batch.timezone
                                    ? timezoneLabel(zone)
                                    : zone}
                            </option>
                        ))}
                    </select>
                    {batch.can.edit && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <button
                                    type="button"
                                    data-test="batch-menu"
                                    aria-label="More actions"
                                    disabled={running}
                                    className="grid size-10 place-items-center rounded-full border border-white/10 bg-panel-2 outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground disabled:opacity-50"
                                >
                                    <Ellipsis className="size-4.5" />
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="min-w-52"
                            >
                                <DropdownMenuItem
                                    className={menuItem}
                                    variant="destructive"
                                    onSelect={() => setDialog('delete')}
                                >
                                    <Trash2 />
                                    Delete batch
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
            </header>

            <AnimatePresence initial={false}>
                {controller.lastImport &&
                    controller.lastImport.ignored_columns.length > 0 && (
                        <Notice
                            key="ignored"
                            tone="plain"
                            test="batch-ignored-columns"
                        >
                            <span className="min-w-0 flex-1 text-pretty">
                                {count(controller.lastImport.added)}{' '}
                                {rowsWord(controller.lastImport.added)} added.
                                We left out{' '}
                                {controller.lastImport.ignored_columns
                                    .length === 1
                                    ? 'a column'
                                    : 'columns'}{' '}
                                we do not read:{' '}
                                {controller.lastImport.ignored_columns.join(
                                    ', ',
                                )}
                                .
                            </span>
                            <button
                                type="button"
                                aria-label="Dismiss"
                                onClick={controller.dismissImport}
                                className="grid size-8 shrink-0 place-items-center rounded-full outline-none hover:bg-white/8 focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                <X className="size-4" />
                            </button>
                        </Notice>
                    )}
                {!batch.can.edit && batch.status !== 'scheduling' && (
                    <Notice key="read-only" tone="plain" test="batch-read-only">
                        Your role can look at this batch but not change it.
                    </Notice>
                )}
                {batch.can.edit &&
                    !batch.can.schedule &&
                    batch.counts.valid > 0 && (
                        <Notice
                            key="no-schedule"
                            tone="plain"
                            test="batch-no-schedule"
                        >
                            Your role can prepare a batch. Ask an editor or
                            admin to open it and schedule it.
                        </Notice>
                    )}
            </AnimatePresence>

            <div className="flex flex-wrap items-center gap-2 px-4 pt-3 sm:px-5">
                <div
                    role="group"
                    aria-label="Show rows"
                    className="inline-flex rounded-full bg-panel-2 p-1"
                >
                    {FILTERS.map(({ key, label }) => (
                        <button
                            key={key}
                            type="button"
                            aria-pressed={filter === key}
                            data-test={`batch-filter-${key}`}
                            onClick={() => setFilter(key)}
                            className={cn(
                                'relative h-9 rounded-full px-3.5 text-sm font-semibold outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                filter === key
                                    ? 'text-foreground'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {filter === key && (
                                <motion.span
                                    layoutId="batch-filter"
                                    transition={spring}
                                    className="absolute inset-0 rounded-full bg-[#33363f]"
                                />
                            )}
                            <span className="relative">
                                {label}{' '}
                                <span
                                    className={cn(
                                        'font-mono text-xs',
                                        key === 'fix' && toFix > 0
                                            ? 'text-bad'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    {count(countFor(key))}
                                </span>
                            </span>
                        </button>
                    ))}
                </div>

                <AnimatePresence initial={false} mode="popLayout">
                    {chosen.length > 0 && editable ? (
                        <motion.div
                            key="bulk"
                            initial={{ opacity: 0, x: -8 }}
                            animate={{ opacity: 1, x: 0, transition: ease }}
                            exit={{ opacity: 0, transition: { duration: 0.1 } }}
                            data-test="batch-bulk"
                            className="flex flex-wrap items-center gap-2"
                        >
                            <span className="pl-1 text-sm font-semibold">
                                {count(chosen.length)} selected
                            </span>
                            <div className="w-52">
                                <ChannelSelect
                                    channels={data.channels}
                                    value={[]}
                                    onChange={(ids) =>
                                        void controller.editRows(chosen, {
                                            channel_ids: ids,
                                        })
                                    }
                                    placeholder="Set channels"
                                    label="Channels for the selected rows"
                                    disabled={acting === 'rows'}
                                />
                            </div>
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                disabled={acting === 'rows'}
                                onClick={() => setDialog('remove-rows')}
                            >
                                <Trash2 />
                                Remove
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                onClick={() => setSelected(new Set())}
                            >
                                Clear
                            </Button>
                        </motion.div>
                    ) : null}
                </AnimatePresence>

                {editable && (
                    <div className="ml-auto flex items-center gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            data-test="batch-add-row"
                            disabled={
                                acting === 'import' ||
                                batch.counts.total >= batch.max_rows
                            }
                            onClick={() =>
                                void controller.addRows({ blank: 1 })
                            }
                        >
                            <Plus />
                            Row
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            data-test="batch-import-more"
                            disabled={batch.counts.total >= batch.max_rows}
                            onClick={() => setDialog('add')}
                        >
                            <Upload />
                            Import
                        </Button>
                    </div>
                )}
            </div>

            <div className="flex min-h-0 flex-1 flex-col px-4 pt-3 sm:px-5">
                {shown.length === 0 ? (
                    <div className="grid flex-1 place-items-center rounded-[22px] border border-white/10 bg-panel/85 p-8 text-center backdrop-blur-xl">
                        <div className="grid justify-items-center gap-2">
                            <Rows3 className="size-7 text-muted-foreground" />
                            <p className="text-[15px] text-muted-foreground">
                                {rows.length === 0
                                    ? 'This batch has no rows yet. Add a row or import a file.'
                                    : filter === 'fix'
                                      ? 'Nothing to fix. Every row here is in order.'
                                      : 'No rows to show here.'}
                            </p>
                        </div>
                    </div>
                ) : (
                    <BatchGrid
                        rows={shown}
                        workspace={workspace}
                        channels={data.channels}
                        defaults={batch.default_channel_ids}
                        editable={editable}
                        selected={selected}
                        onSelect={onSelect}
                        onSelectAll={onSelectAll}
                        onEdit={controller.editRow}
                        onOpen={setOpened}
                    />
                )}
            </div>

            <footer className="grid gap-2.5 px-4 pt-3 pb-4 sm:px-5">
                <AnimatePresence initial={false}>
                    {controller.scheduleError && (
                        <FooterNote
                            key="refused"
                            tone="bad"
                            test="batch-refused"
                        >
                            <CircleAlert className="size-4.5 shrink-0" />
                            <span className="min-w-0 flex-1 text-pretty">
                                {controller.scheduleError}
                            </span>
                            <button
                                type="button"
                                aria-label="Dismiss"
                                onClick={controller.clearScheduleError}
                                className="grid size-8 shrink-0 place-items-center rounded-full outline-none hover:bg-white/8 focus-visible:ring-2 focus-visible:ring-foreground"
                            >
                                <X className="size-4" />
                            </button>
                        </FooterNote>
                    )}
                    {!controller.scheduleError &&
                        over.map((month) => (
                            <FooterNote
                                key={month.month}
                                tone="warn"
                                test="batch-over-limit"
                            >
                                <CircleAlert className="size-4.5 shrink-0" />
                                <span className="text-pretty">
                                    {monthYear(month.month)}: the ready rows
                                    need {count(month.needed)} posts and your
                                    plan has {count(month.remaining ?? 0)} left.
                                    Remove rows, move them to another month, or
                                    upgrade.{' '}
                                    <a
                                        href={`${billing(workspace).url}#plans`}
                                        data-test="batch-see-plans"
                                        className="font-semibold underline underline-offset-4 outline-none hover:no-underline focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        See plans
                                    </a>
                                </span>
                            </FooterNote>
                        ))}
                    {batch.status === 'failed' && batch.error && (
                        <FooterNote
                            key="stopped"
                            tone="bad"
                            test="batch-stopped"
                        >
                            <CircleAlert className="size-4.5 shrink-0" />
                            <span className="text-pretty">{batch.error}</span>
                        </FooterNote>
                    )}
                </AnimatePresence>

                <div className="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-[22px] border border-white/10 bg-panel/85 px-4 py-3 backdrop-blur-xl">
                    {batch.progress ? (
                        <Progress batch={batch} />
                    ) : (
                        <p
                            data-test="batch-summary"
                            className="min-w-0 flex-1 text-[15px] text-pretty"
                        >
                            <span className="font-semibold">
                                {count(batch.counts.total)}{' '}
                                {rowsWord(batch.counts.total)}
                            </span>
                            <span className="text-muted-foreground">
                                {' · '}
                                <span className="text-ok">
                                    {count(batch.counts.valid)} ready
                                </span>
                                {toFix > 0 && (
                                    <>
                                        {' · '}
                                        <span className="text-bad">
                                            {count(toFix)} to fix
                                        </span>
                                    </>
                                )}
                                {batch.counts.scheduled > 0 && (
                                    <>
                                        {' · '}
                                        <span className="text-plan">
                                            {count(batch.counts.scheduled)}{' '}
                                            scheduled
                                        </span>
                                    </>
                                )}
                                {range &&
                                    ` · ${dayRange(range.from, range.to)}`}
                            </span>
                        </p>
                    )}

                    {batch.can.schedule && (
                        <Button
                            type="button"
                            size="lg"
                            data-test="batch-schedule"
                            disabled={
                                acting !== null ||
                                (running && !resumable) ||
                                (!resumable && batch.counts.valid === 0)
                            }
                            onClick={() =>
                                resumable
                                    ? void controller.schedule()
                                    : setDialog('schedule')
                            }
                            className="ml-auto"
                        >
                            {acting === 'schedule' ||
                            (running && !resumable) ? (
                                <Spinner />
                            ) : (
                                <CalendarClock />
                            )}
                            {resumable
                                ? 'Carry on scheduling'
                                : running
                                  ? 'Scheduling'
                                  : batch.counts.valid > 0
                                    ? `Schedule ${count(batch.counts.valid)} ${rowsWord(batch.counts.valid)}`
                                    : 'Schedule'}
                        </Button>
                    )}
                </div>
            </footer>

            {openedRow && (
                <RowDialog
                    key={openedRow.id}
                    row={openedRow}
                    channels={data.channels}
                    defaults={batch.default_channel_ids}
                    editable={editable}
                    onSave={controller.editRow}
                    onRemove={(id) => void controller.removeRows([id])}
                    onClose={() => setOpened(null)}
                />
            )}

            <Dialog
                open={dialog === 'schedule'}
                onOpenChange={(open) => !open && setDialog(null)}
            >
                <DialogContent data-test="batch-schedule-dialog">
                    <DialogHeader>
                        <DialogTitle>
                            Schedule {count(batch.counts.valid)}{' '}
                            {batch.counts.valid === 1 ? 'post' : 'posts'}?
                        </DialogTitle>
                        <DialogDescription>
                            {range
                                ? `They go out ${range.from === range.to ? 'on' : 'from'} ${dayRange(range.from, range.to)}, at the times in the grid (${timezoneLabel(batch.timezone)}).`
                                : `They go out at the times in the grid (${timezoneLabel(batch.timezone)}).`}{' '}
                            {toFix > 0
                                ? `${count(toFix)} ${toFix === 1 ? 'row that needs' : 'rows that need'} fixing ${toFix === 1 ? 'stays' : 'stay'} here for later.`
                                : 'Each one becomes a post on Plan that you can still change.'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Not yet
                            </Button>
                        </DialogClose>
                        <Button
                            data-test="batch-schedule-confirm"
                            disabled={acting !== null}
                            onClick={() => {
                                setDialog(null);
                                setSelected(new Set());
                                void controller.schedule();
                            }}
                        >
                            <Send />
                            Schedule
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={dialog === 'remove-rows'}
                onOpenChange={(open) => !open && setDialog(null)}
            >
                <DialogContent data-test="batch-remove-rows-dialog">
                    <DialogHeader>
                        <DialogTitle>
                            Remove {count(chosen.length)}{' '}
                            {rowsWord(chosen.length)}?
                        </DialogTitle>
                        <DialogDescription>
                            They are taken out of this batch. This cannot be
                            undone.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Keep them
                            </Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            data-test="batch-remove-rows-confirm"
                            onClick={() => {
                                setDialog(null);
                                void controller
                                    .removeRows(chosen)
                                    .then(() => setSelected(new Set()));
                            }}
                        >
                            <Trash2 />
                            Remove
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={dialog === 'delete'}
                onOpenChange={(open) => !open && setDialog(null)}
            >
                <DialogContent data-test="batch-delete-dialog">
                    <DialogHeader>
                        <DialogTitle>Delete this batch?</DialogTitle>
                        <DialogDescription>
                            Its {count(batch.counts.total)}{' '}
                            {rowsWord(batch.counts.total)} are removed.
                            {batch.counts.scheduled > 0 &&
                                ` The ${count(batch.counts.scheduled)} ${batch.counts.scheduled === 1 ? 'post' : 'posts'} it already scheduled ${batch.counts.scheduled === 1 ? 'stays' : 'stay'} on Plan.`}{' '}
                            This cannot be undone.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Keep batch
                            </Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            data-test="batch-delete-confirm"
                            disabled={acting !== null}
                            onClick={() => {
                                setDialog(null);
                                void controller.remove();
                            }}
                        >
                            <Trash2 />
                            Delete
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog
                open={dialog === 'add'}
                onOpenChange={(open) => !open && setDialog(null)}
            >
                <DialogContent
                    data-test="batch-import-dialog"
                    className="sm:max-w-2xl"
                >
                    <DialogHeader>
                        <DialogTitle>Add rows</DialogTitle>
                        <DialogDescription>
                            New rows go to the end of the batch. Up to{' '}
                            {count(batch.max_rows)} rows fit in one batch.
                        </DialogDescription>
                    </DialogHeader>
                    <FileDrop
                        busy={acting === 'import'}
                        onImport={(csv) =>
                            void controller
                                .addRows({ csv })
                                .then((ok) => ok && setDialog(null))
                        }
                    />
                    <PasteBox
                        busy={acting === 'import'}
                        onImport={(csv) =>
                            void controller
                                .addRows({ csv })
                                .then((ok) => ok && setDialog(null))
                        }
                    />
                    <ColumnGuide columns={columns} workspace={workspace} />
                </DialogContent>
            </Dialog>
        </Shell>
    );
}

/** The full-screen frame of the Batch screen. */
function Shell({ children }: { children: ReactNode }) {
    return (
        <motion.div
            initial={{ opacity: 0, scale: 0.98 }}
            animate={{ opacity: 1, scale: 1 }}
            transition={ease}
            style={{ '--c': 'var(--color-plan)' } as CSSProperties}
            data-test="batch"
            className="flex h-full flex-col"
        >
            {children}
        </motion.div>
    );
}

function Notice({
    tone,
    test,
    children,
}: {
    tone: 'warn' | 'bad' | 'plain';
    test: string;
    children: ReactNode;
}) {
    return (
        <motion.div
            role={tone === 'plain' ? 'status' : 'alert'}
            data-test={test}
            initial={{ opacity: 0, y: -8 }}
            animate={{ opacity: 1, y: 0, transition: ease }}
            exit={{ opacity: 0, transition: { duration: 0.1 } }}
            className={cn(
                'mx-4 mt-3 flex flex-wrap items-center gap-3 rounded-[18px] border px-4 py-3 text-[15px] font-medium sm:mx-5',
                tone === 'warn' && 'border-warn/40 bg-warn/10 text-warn',
                tone === 'bad' && 'border-bad/40 bg-bad/10 text-bad',
                tone === 'plain' &&
                    'border-white/10 bg-panel/85 text-foreground',
            )}
        >
            {children}
        </motion.div>
    );
}

function FooterNote({
    tone,
    test,
    children,
}: {
    tone: 'warn' | 'bad';
    test: string;
    children: ReactNode;
}) {
    return (
        <motion.div
            role="alert"
            data-test={test}
            initial={{ opacity: 0, y: 8 }}
            animate={{ opacity: 1, y: 0, transition: ease }}
            exit={{ opacity: 0, transition: { duration: 0.1 } }}
            className={cn(
                'flex items-center gap-2.5 rounded-[18px] border px-4 py-2.5 text-[15px] font-medium',
                tone === 'warn'
                    ? 'border-warn/40 bg-warn/10 text-warn'
                    : 'border-bad/40 bg-bad/10 text-bad',
            )}
        >
            {children}
        </motion.div>
    );
}

/** How far the scheduling run is. */
function Progress({ batch }: { batch: Batch }) {
    const progress = batch.progress ?? { total: 0, done: 0, stalled: false };
    const share = progress.total > 0 ? progress.done / progress.total : 0;
    const stopped = batch.status === 'failed' || progress.stalled;

    return (
        <div data-test="batch-progress" className="grid min-w-56 flex-1 gap-2">
            <p className="text-[15px]" aria-live="polite">
                <span className="font-semibold">
                    {stopped ? 'Scheduling stopped at' : 'Scheduling'}{' '}
                    {count(progress.done)} of {count(progress.total)}
                </span>
                <span className="text-muted-foreground">
                    {stopped
                        ? ' · It carries on by itself within a few minutes, or press Carry on scheduling. Nothing is scheduled twice.'
                        : ' · You can leave this page; it keeps going.'}
                </span>
            </p>
            <div
                role="progressbar"
                aria-label="Rows scheduled"
                aria-valuemin={0}
                aria-valuemax={progress.total}
                aria-valuenow={progress.done}
                className="h-2 overflow-hidden rounded-full bg-white/8"
            >
                <motion.div
                    initial={false}
                    animate={{ width: `${Math.round(share * 100)}%` }}
                    transition={spring}
                    className={cn(
                        'h-full rounded-full',
                        stopped
                            ? 'bg-warn'
                            : 'bg-linear-to-r from-plan to-inbox',
                    )}
                />
            </div>
        </div>
    );
}

type StartProps = {
    workspace: string;
    columns: BatchColumn[];
    busy: boolean;
    recent: Batch[];
    canDraft: boolean;
    onImport: (csv: string, source: 'csv' | 'paste') => void;
    onEmpty: () => void;
};

/** Before there is a batch: three ways to begin, and the batches that are waiting. */
function Start({
    workspace,
    columns,
    busy,
    recent,
    canDraft,
    onImport,
    onEmpty,
}: StartProps) {
    return (
        <div className="min-h-0 flex-1 [scrollbar-width:thin] [scrollbar-color:#3a3d47_transparent] overflow-y-auto">
            <motion.div
                variants={stagger}
                initial="hidden"
                animate="show"
                className="mx-auto flex w-full max-w-[1440px] flex-col gap-7 px-4 pt-3.5 pb-16 sm:px-6 xl:px-12 2xl:px-16"
            >
                <motion.div variants={fadeUp}>
                    <Button asChild size="sm" variant="secondary">
                        <Link
                            href={plan().url}
                            data-test="batch-close"
                        >
                            <ChevronLeft />
                            Plan
                        </Link>
                    </Button>
                </motion.div>

                <motion.div variants={fadeUp} className="grid gap-3">
                    <h1 className="font-display text-[clamp(2.1rem,5vw,3.1rem)] leading-none font-extrabold tracking-[-0.035em] text-balance">
                        Schedule a whole month{' '}
                        <span className="bg-linear-to-r from-plan to-inbox bg-clip-text text-transparent">
                            in one go
                        </span>
                    </h1>
                    <p className="max-w-[62ch] text-[17px] text-pretty text-muted-foreground">
                        One row is one post. Bring your rows in, fix what we
                        flag, then schedule everything that is ready at once.
                    </p>
                </motion.div>

                {!canDraft ? (
                    <motion.p
                        variants={fadeUp}
                        role="status"
                        className="rounded-[20px] border border-white/10 bg-panel/85 p-6 text-[15px] text-muted-foreground"
                    >
                        Your role cannot write posts in this workspace.
                    </motion.p>
                ) : (
                    <div className="grid gap-4 lg:grid-cols-3">
                        <StartTile
                            step="1"
                            title="Upload a CSV"
                            test="batch-start-file"
                        >
                            <FileDrop busy={busy} onImport={onImport} />
                        </StartTile>
                        <StartTile
                            step="2"
                            title="Paste from a spreadsheet"
                            test="batch-start-paste"
                        >
                            <PasteBox busy={busy} onImport={onImport} />
                        </StartTile>
                        <StartTile
                            step="3"
                            title="Start with an empty grid"
                            test="batch-start-empty"
                        >
                            <p className="text-[15px] text-pretty text-muted-foreground">
                                Type your posts row by row, like in a
                                spreadsheet.
                            </p>
                            <Button
                                type="button"
                                variant="secondary"
                                className="justify-self-start"
                                disabled={busy}
                                data-test="batch-empty"
                                onClick={onEmpty}
                            >
                                {busy ? <Spinner /> : <Rows3 />}
                                Open an empty grid
                            </Button>
                        </StartTile>
                    </div>
                )}

                <motion.div
                    variants={fadeUp}
                    className="rounded-[20px] border border-white/10 bg-panel/85 p-6 backdrop-blur-xl"
                >
                    <ColumnGuide columns={columns} workspace={workspace} />
                </motion.div>

                {recent.length > 0 && (
                    <motion.section
                        variants={fadeUp}
                        aria-label="Your batches"
                        className="grid gap-3"
                    >
                        <h2 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                            Carry on with a batch
                        </h2>
                        <ul className="grid gap-2">
                            {recent.map((item) => (
                                <RecentBatch
                                    key={item.id}
                                    batch={item}
                                    workspace={workspace}
                                />
                            ))}
                        </ul>
                    </motion.section>
                )}
            </motion.div>
        </div>
    );
}

function StartTile({
    step,
    title,
    test,
    children,
}: {
    step: string;
    title: string;
    test: string;
    children: ReactNode;
}) {
    return (
        <motion.section
            variants={fadeUp}
            data-test={test}
            className="grid content-start gap-4 rounded-[20px] border border-white/10 bg-panel/85 p-6 backdrop-blur-xl"
        >
            <h2 className="flex items-center gap-3 font-display text-2xl leading-tight font-extrabold tracking-[-0.02em]">
                <span className="grid size-8 shrink-0 place-items-center rounded-full bg-linear-to-br from-plan to-inbox font-mono text-sm text-[#1b0d06]">
                    {step}
                </span>
                {title}
            </h2>
            {children}
        </motion.section>
    );
}

function RecentBatch({
    batch,
    workspace,
}: {
    batch: Batch;
    workspace: string;
}) {
    const left =
        batch.counts.valid + batch.counts.invalid + batch.counts.failed;

    return (
        <motion.li {...lift}>
            <Link
                href={
                    BatchPageController.edit({
                        batch: batch.id,
                    }).url
                }
                data-test="batch-recent"
                className="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-[18px] border border-white/10 bg-panel/85 px-5 py-4 outline-none hover:bg-panel-2 focus-visible:ring-2 focus-visible:ring-foreground"
            >
                <span className="min-w-0 flex-1 truncate text-[17px] font-semibold">
                    {batch.name ?? 'Untitled batch'}
                </span>
                <span className="text-sm text-muted-foreground">
                    {count(batch.counts.total)} {rowsWord(batch.counts.total)}
                    {batch.counts.scheduled > 0 &&
                        ` · ${count(batch.counts.scheduled)} scheduled`}
                    {left > 0 && ` · ${count(left)} still open`}
                    {batch.author && ` · ${batch.author.name}`}
                </span>
                <span
                    className={cn(
                        'rounded-full px-2.5 py-1 text-[13px] font-semibold',
                        batch.status === 'completed'
                            ? 'bg-plan/15 text-plan'
                            : batch.status === 'failed'
                              ? 'bg-bad/12 text-bad'
                              : 'bg-white/8 text-foreground',
                    )}
                >
                    {batch.status_label}
                </span>
            </Link>
        </motion.li>
    );
}
