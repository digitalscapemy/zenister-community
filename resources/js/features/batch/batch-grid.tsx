import { Link } from '@inertiajs/react';
import {
    ArrowUpRight,
    CircleAlert,
    ImagePlus,
    Link2,
    SlidersHorizontal,
    TriangleAlert,
} from 'lucide-react';
import { memo, useEffect, useMemo, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { Checkbox } from '@/components/ui/checkbox';
import { Spinner } from '@/components/ui/spinner';
import { ChannelSelect } from '@/features/batch/channel-select';
import {
    errorsOf,
    hasError,
    isOpen,
    rowTone,
    warningsOf,
} from '@/features/batch/rows';
import { cn } from '@/lib/utils';
import { edit as editPost } from '@/routes/posts';
import type { BatchRow, BatchRowChanges, ComposerChannel } from '@/types';

/** Every row is this tall, which is what lets the grid draw only the rows in view. */
const ROW = 66;

/** Rows drawn above and below what is visible, so scrolling never shows a gap. */
const OVERSCAN = 8;

const COLUMNS =
    'grid grid-cols-[40px_52px_minmax(280px,1fr)_152px_118px_196px_112px_150px] items-start gap-x-2';

const cell =
    'h-9 w-full min-w-0 rounded-xl border border-white/10 bg-panel-2 px-2.5 text-sm outline-none placeholder:text-muted-foreground/60 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60 aria-invalid:border-bad';

const isDay = (value: string) => /^\d{4}-\d{2}-\d{2}$/.test(value);
const isTime = (value: string) => /^\d{2}:\d{2}$/.test(value);

type Props = {
    rows: BatchRow[];
    workspace: string;
    channels: ComposerChannel[];
    /** The batch's default channels: where a row goes that names none. */
    defaults: string[];
    /** False = nothing can be changed (no permission, or a run is going). */
    editable: boolean;
    selected: Set<string>;
    onSelect: (id: string, checked: boolean, range: boolean) => void;
    onSelectAll: (checked: boolean) => void;
    onEdit: (id: string, changes: BatchRowChanges) => void;
    /** Open the row with everything it has: media, options, every issue. */
    onOpen: (id: string) => void;
};

/**
 * The batch as a grid: one row is one post. Only the rows in view are in
 * the page, so 5,000 rows scroll like 50.
 */
export function BatchGrid({
    rows,
    workspace,
    channels,
    defaults,
    editable,
    selected,
    onSelect,
    onSelectAll,
    onEdit,
    onOpen,
}: Props) {
    const scroller = useRef<HTMLDivElement>(null);
    const [top, setTop] = useState(0);
    const [height, setHeight] = useState(600);

    useEffect(() => {
        const element = scroller.current;

        if (!element) {
            return;
        }

        const measure = () => setHeight(element.clientHeight);
        const observer = new ResizeObserver(measure);

        measure();
        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    const first = Math.max(0, Math.floor(top / ROW) - OVERSCAN);
    const last = Math.min(
        rows.length,
        Math.ceil((top + height) / ROW) + OVERSCAN,
    );

    const open = useMemo(() => rows.filter(isOpen), [rows]);
    const allSelected =
        open.length > 0 && open.every((row) => selected.has(row.id));
    const someSelected = open.some((row) => selected.has(row.id));

    return (
        <div
            ref={scroller}
            data-test="batch-grid"
            role="grid"
            aria-label="Batch rows"
            aria-rowcount={rows.length}
            onScroll={(event) => setTop(event.currentTarget.scrollTop)}
            className="min-h-0 flex-1 [scrollbar-width:thin] [scrollbar-color:#3a3d47_transparent] overflow-auto rounded-[22px] border border-white/10 bg-panel/85 backdrop-blur-xl"
        >
            <div className="min-w-[1140px]">
                <div
                    role="row"
                    className={cn(
                        COLUMNS,
                        'sticky top-0 z-10 items-center border-b border-white/10 bg-panel px-3 py-2.5 text-[13px] font-semibold text-muted-foreground',
                    )}
                >
                    <span
                        role="columnheader"
                        className="grid place-items-center"
                    >
                        <Checkbox
                            aria-label="Select every row that can still be changed"
                            data-test="batch-select-all"
                            disabled={!editable || open.length === 0}
                            checked={
                                allSelected
                                    ? true
                                    : someSelected
                                      ? 'indeterminate'
                                      : false
                            }
                            onCheckedChange={(checked) =>
                                onSelectAll(checked === true)
                            }
                            className="size-5 rounded-md"
                        />
                    </span>
                    <span role="columnheader">#</span>
                    <span role="columnheader">Caption</span>
                    <span role="columnheader">Day</span>
                    <span role="columnheader">Time</span>
                    <span role="columnheader">Channels</span>
                    <span role="columnheader">Media</span>
                    <span role="columnheader">Status</span>
                </div>

                <div className="relative" style={{ height: rows.length * ROW }}>
                    {rows.slice(first, last).map((row, index) => (
                        <GridRow
                            key={row.id}
                            row={row}
                            offset={(first + index) * ROW}
                            workspace={workspace}
                            channels={channels}
                            defaults={defaults}
                            editable={editable}
                            selected={selected.has(row.id)}
                            onSelect={onSelect}
                            onEdit={onEdit}
                            onOpen={onOpen}
                        />
                    ))}
                </div>
            </div>
        </div>
    );
}

type RowProps = {
    row: BatchRow;
    offset: number;
    workspace: string;
    channels: ComposerChannel[];
    defaults: string[];
    editable: boolean;
    selected: boolean;
    onSelect: (id: string, checked: boolean, range: boolean) => void;
    onEdit: (id: string, changes: BatchRowChanges) => void;
    onOpen: (id: string) => void;
};

/** Enter finishes a cell, the way it does in a spreadsheet. */
const finishOnEnter = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === 'Enter') {
        event.currentTarget.blur();
    }
};

const GridRow = memo(function GridRow({
    row,
    offset,
    workspace: _workspace,
    channels,
    defaults,
    editable,
    selected,
    onSelect,
    onEdit,
    onOpen,
}: RowProps) {
    const open = editable && isOpen(row);
    const errors = errorsOf(row);
    const warnings = warningsOf(row);
    const tone = rowTone(row);
    const note =
        errors[0] ?? (row.status === 'valid' ? warnings[0] : undefined);
    const more = (errors.length > 0 ? errors.length : warnings.length) - 1;

    /** Hand a cell's new value over when it really changed. */
    const commit = (field: 'text' | 'date' | 'time', value: string) => {
        if (value.trim() !== row[field]) {
            onEdit(row.id, { [field]: value.trim() });
        }
    };

    const thumbs = row.media.filter((item) => item.file?.thumbnail_url);

    return (
        <div
            role="row"
            aria-rowindex={row.row_no}
            data-test="batch-row"
            data-status={row.status}
            style={{ transform: `translateY(${offset}px)`, height: ROW }}
            className={cn(
                COLUMNS,
                'absolute inset-x-0 top-0 border-b border-white/6 px-3 pt-2.5',
                selected && 'bg-white/4',
            )}
        >
            <span role="gridcell" className="grid h-9 place-items-center">
                <Checkbox
                    aria-label={`Select row ${row.row_no}`}
                    disabled={!open}
                    checked={selected}
                    onClick={(event) =>
                        onSelect(row.id, !selected, event.shiftKey)
                    }
                    className="size-5 rounded-md"
                />
            </span>

            <span
                role="gridcell"
                className="flex h-9 items-center font-mono text-[13px] text-muted-foreground"
            >
                {row.row_no}
            </span>

            <div role="gridcell" className="min-w-0">
                <input
                    // The server's value is the truth: a new one resets what is typed here.
                    key={row.text}
                    type="text"
                    defaultValue={row.text.replace(/\n/g, ' ')}
                    readOnly={!open || row.text.includes('\n')}
                    onFocus={() => {
                        // More than one line is written in the row's own window.
                        if (open && row.text.includes('\n')) {
                            onOpen(row.id);
                        }
                    }}
                    onBlur={(event) =>
                        open &&
                        !row.text.includes('\n') &&
                        commit('text', event.currentTarget.value)
                    }
                    onKeyDown={finishOnEnter}
                    aria-label={`Caption of row ${row.row_no}`}
                    aria-invalid={hasError(row, 'text') || undefined}
                    placeholder="Write the caption"
                    className={cn(cell, !open && 'opacity-70')}
                />
                {note && (
                    <button
                        type="button"
                        onClick={() => onOpen(row.id)}
                        title={note.message}
                        data-test="batch-row-issue"
                        className={cn(
                            'mt-0.5 flex h-5 max-w-full items-center gap-1 rounded-sm text-left text-[12.5px] font-medium outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                            note.severity === 'error'
                                ? 'text-bad'
                                : 'text-warn',
                        )}
                    >
                        {note.severity === 'error' ? (
                            <CircleAlert className="size-3.5 shrink-0" />
                        ) : (
                            <TriangleAlert className="size-3.5 shrink-0" />
                        )}
                        <span className="truncate">{note.message}</span>
                        {more > 0 && (
                            <span className="shrink-0 underline underline-offset-2">
                                +{more} more
                            </span>
                        )}
                    </button>
                )}
            </div>

            <div role="gridcell">
                <input
                    key={row.date}
                    // A day that cannot be read is shown as it was typed, so it can be seen and fixed.
                    type={row.date === '' || isDay(row.date) ? 'date' : 'text'}
                    defaultValue={row.date}
                    readOnly={!open}
                    onBlur={(event) =>
                        open && commit('date', event.currentTarget.value)
                    }
                    onKeyDown={finishOnEnter}
                    aria-label={`Day of row ${row.row_no}`}
                    aria-invalid={hasError(row, 'date') || undefined}
                    placeholder="2026-12-01"
                    className={cn(cell, !open && 'opacity-70')}
                />
            </div>

            <div role="gridcell">
                <input
                    key={row.time}
                    type={row.time === '' || isTime(row.time) ? 'time' : 'text'}
                    defaultValue={row.time}
                    readOnly={!open}
                    onBlur={(event) =>
                        open && commit('time', event.currentTarget.value)
                    }
                    onKeyDown={finishOnEnter}
                    aria-label={`Time of row ${row.row_no}`}
                    aria-invalid={hasError(row, 'time') || undefined}
                    placeholder="09:00"
                    className={cn(cell, !open && 'opacity-70')}
                />
            </div>

            <div role="gridcell" className="min-w-0">
                <ChannelSelect
                    channels={channels}
                    value={row.channel_ids}
                    fallback={row.unmatched_channels.length > 0 ? [] : defaults}
                    onChange={(ids) => onEdit(row.id, { channel_ids: ids })}
                    placeholder={
                        row.unmatched_channels.length > 0
                            ? row.unmatched_channels.join(', ')
                            : 'Pick channels'
                    }
                    label={`Channels of row ${row.row_no}`}
                    disabled={!open}
                    invalid={hasError(row, 'channels')}
                />
            </div>

            <div role="gridcell">
                <button
                    type="button"
                    onClick={() => onOpen(row.id)}
                    aria-label={
                        row.media.length === 0
                            ? `Add media to row ${row.row_no}`
                            : `Media of row ${row.row_no}: ${row.media.length}`
                    }
                    aria-invalid={hasError(row, 'media') || undefined}
                    className={cn(
                        cell,
                        'flex items-center gap-1.5 text-left hover:bg-accent',
                        !open && 'opacity-70',
                    )}
                >
                    {row.media.length === 0 ? (
                        <>
                            <ImagePlus className="size-4 shrink-0 text-muted-foreground" />
                            <span className="truncate text-muted-foreground">
                                {open ? 'Add' : 'None'}
                            </span>
                        </>
                    ) : thumbs.length > 0 ? (
                        <>
                            {thumbs.slice(0, 2).map((item) => (
                                <img
                                    key={item.value}
                                    src={item.file?.thumbnail_url ?? ''}
                                    alt=""
                                    className="size-6 shrink-0 rounded-md object-cover"
                                />
                            ))}
                            {row.media.length > 2 && (
                                <span className="font-mono text-xs text-muted-foreground">
                                    +{row.media.length - 2}
                                </span>
                            )}
                        </>
                    ) : (
                        <>
                            <Link2 className="size-4 shrink-0 text-muted-foreground" />
                            <span className="truncate">
                                {row.media.length === 1
                                    ? '1 file'
                                    : `${row.media.length} files`}
                            </span>
                        </>
                    )}
                </button>
            </div>

            <div role="gridcell" className="flex h-9 items-center gap-1.5">
                <span
                    data-test="batch-row-status"
                    className={cn(
                        'inline-flex h-7 min-w-0 items-center gap-1.5 rounded-full px-2.5 text-[13px] font-semibold',
                        tone.className,
                    )}
                >
                    {row.status === 'queued' && (
                        <Spinner className="size-3.5" />
                    )}
                    <span className="truncate">{tone.label}</span>
                </span>
                {row.status === 'scheduled' && row.post_id ? (
                    <Link
                        href={
                            editPost({
                                post: row.post_id,
                            }).url
                        }
                        aria-label={`Open the post of row ${row.row_no}`}
                        className="grid size-8 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/8 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        <ArrowUpRight className="size-4" />
                    </Link>
                ) : (
                    <button
                        type="button"
                        onClick={() => onOpen(row.id)}
                        aria-label={`Open row ${row.row_no}`}
                        data-test="batch-row-open"
                        className="grid size-8 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-white/8 hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        <SlidersHorizontal className="size-4" />
                    </button>
                )}
            </div>
        </div>
    );
});
