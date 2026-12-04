import type { BatchField, BatchIssue, BatchRow, BatchRowStatus } from '@/types';

/** Which rows the grid shows. */
export type RowFilter = 'all' | 'fix' | 'ready' | 'scheduled';

export const FILTERS: { key: RowFilter; label: string }[] = [
    { key: 'all', label: 'All' },
    { key: 'fix', label: 'To fix' },
    { key: 'ready', label: 'Ready' },
    { key: 'scheduled', label: 'Scheduled' },
];

export function matchesFilter(row: BatchRow, filter: RowFilter): boolean {
    switch (filter) {
        case 'fix':
            return row.status === 'invalid' || row.status === 'failed';
        case 'ready':
            return row.status === 'valid' || row.status === 'queued';
        case 'scheduled':
            return row.status === 'scheduled';
        default:
            return true;
    }
}

/** Whether the row can still be changed or removed. */
export const isOpen = (row: BatchRow) =>
    row.status === 'valid' ||
    row.status === 'invalid' ||
    row.status === 'failed';

export const errorsOf = (row: BatchRow): BatchIssue[] =>
    row.status === 'scheduled'
        ? []
        : row.issues.filter((issue) => issue.severity === 'error');

export const warningsOf = (row: BatchRow): BatchIssue[] =>
    row.issues.filter((issue) => issue.severity === 'warning');

/** Whether a column of the row has something that must be fixed. */
export const hasError = (row: BatchRow, ...fields: BatchField[]) =>
    errorsOf(row).some((issue) => fields.includes(issue.field));

type Tone = { label: string; className: string };

const TONES: Record<BatchRowStatus, Tone> = {
    valid: { label: 'Ready', className: 'bg-ok/12 text-ok' },
    invalid: { label: 'To fix', className: 'bg-bad/12 text-bad' },
    queued: { label: 'Waiting', className: 'bg-white/8 text-foreground' },
    scheduled: { label: 'Scheduled', className: 'bg-plan/15 text-plan' },
    failed: { label: 'Not scheduled', className: 'bg-bad/12 text-bad' },
};

export function rowTone(row: BatchRow): Tone {
    if (row.status === 'valid' && warningsOf(row).length > 0) {
        return { label: 'Ready, check', className: 'bg-warn/12 text-warn' };
    }

    return TONES[row.status];
}

/** The first and last day of the rows that are ready, for "1 Dec to 14 Feb". */
export function readyRange(
    rows: BatchRow[],
): { from: string; to: string } | null {
    let from: string | null = null;
    let to: string | null = null;

    for (const row of rows) {
        if (row.status !== 'valid' || !/^\d{4}-\d{2}-\d{2}$/.test(row.date)) {
            continue;
        }

        if (from === null || row.date < from) {
            from = row.date;
        }

        if (to === null || row.date > to) {
            to = row.date;
        }
    }

    return from !== null && to !== null ? { from, to } : null;
}

/** Read a file the person picked as text. */
export function readTextFile(file: File): Promise<string> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();

        reader.onload = () =>
            resolve(typeof reader.result === 'string' ? reader.result : '');
        reader.onerror = () =>
            reject(new Error('That file could not be read. Try again.'));
        reader.readAsText(file);
    });
}
