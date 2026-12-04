import { ClipboardPaste, Download, FileUp } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import BatchController from '@/actions/App/Http/Controllers/Posts/BatchController';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { errorMessage } from '@/features/batch/api';
import { readTextFile } from '@/features/batch/rows';
import { cn } from '@/lib/utils';
import type { BatchColumn } from '@/types';

/** The largest file the server takes (5 MB). */
const MAX_BYTES = 5 * 1024 * 1024;

type ImportProps = {
    busy: boolean;
    /** Hand over CSV text: from a file (`csv`) or pasted (`paste`). */
    onImport: (csv: string, source: 'csv' | 'paste') => void;
};

/** Drop a CSV file here, or browse for one. */
export function FileDrop({ busy, onImport }: ImportProps) {
    const input = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);

    const take = async (file: File | undefined) => {
        if (!file) {
            return;
        }

        if (file.size > MAX_BYTES) {
            toast.error(
                'That file is larger than 5 MB. Split it into smaller files.',
            );

            return;
        }

        try {
            onImport(await readTextFile(file), 'csv');
        } catch (error) {
            toast.error(errorMessage(error));
        }
    };

    return (
        <div
            data-test="batch-drop"
            onDragOver={(event) => {
                event.preventDefault();
                setOver(true);
            }}
            onDragLeave={() => setOver(false)}
            onDrop={(event) => {
                event.preventDefault();
                setOver(false);
                void take(event.dataTransfer.files[0]);
            }}
            className={cn(
                'grid justify-items-start gap-3 rounded-[20px] border-2 border-dashed p-5 transition-colors',
                over ? 'border-plan bg-plan/8' : 'border-white/15',
            )}
        >
            <FileUp className="size-7 text-plan" />
            <p className="text-[15px] text-pretty text-muted-foreground">
                Drop a CSV file here. One line is one post.
            </p>
            <input
                ref={input}
                type="file"
                accept=".csv,.tsv,.txt,text/csv,text/plain"
                className="sr-only"
                tabIndex={-1}
                aria-hidden
                onChange={(event) => {
                    void take(event.target.files?.[0]);
                    event.target.value = '';
                }}
            />
            <Button
                type="button"
                disabled={busy}
                data-test="batch-choose-file"
                onClick={() => input.current?.click()}
            >
                {busy ? <Spinner /> : <FileUp />}
                Choose a file
            </Button>
        </div>
    );
}

/** Paste cells copied from a spreadsheet, or CSV text. */
export function PasteBox({ busy, onImport }: ImportProps) {
    const [text, setText] = useState('');

    return (
        <div className="grid gap-3">
            <textarea
                value={text}
                onChange={(event) => setText(event.target.value)}
                rows={5}
                spellCheck={false}
                data-test="batch-paste"
                aria-label="Rows pasted from a spreadsheet"
                placeholder={
                    'text\tdate\ttime\nOur winter menu is here\t2026-12-01\t09:00'
                }
                className="w-full resize-y rounded-2xl border border-white/10 bg-panel-2 px-3.5 py-3 font-mono text-[13px] leading-relaxed outline-none placeholder:text-muted-foreground/50 focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
            />
            <Button
                type="button"
                variant="secondary"
                className="justify-self-start"
                disabled={busy || text.trim() === ''}
                data-test="batch-paste-add"
                onClick={() => {
                    onImport(text, 'paste');
                    setText('');
                }}
            >
                {busy ? <Spinner /> : <ClipboardPaste />}
                Add these rows
            </Button>
        </div>
    );
}

/** The columns an import understands, and the template to start from. */
export function ColumnGuide({
    columns,
    workspace: _workspace,
    className,
}: {
    columns: BatchColumn[];
    workspace: string;
    className?: string;
}) {
    return (
        <div className={cn('grid gap-3', className)}>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <h3 className="font-display text-xl font-extrabold tracking-[-0.02em]">
                    Columns we read
                </h3>
                <Button
                    asChild
                    size="sm"
                    variant="secondary"
                    className="ml-auto"
                >
                    <a
                        href={BatchController.template().url}
                        download
                        data-test="batch-template"
                    >
                        <Download />
                        Download the template
                    </a>
                </Button>
            </div>
            <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                {columns.map((column) => (
                    <div key={column.name} className="flex gap-3">
                        <dt className="w-24 shrink-0 font-mono text-[13px] leading-6 text-plan">
                            {column.name}
                        </dt>
                        <dd className="text-sm leading-6 text-pretty text-muted-foreground">
                            {column.help}
                        </dd>
                    </div>
                ))}
            </dl>
            <p className="text-[13px] text-pretty text-muted-foreground">
                The first line names the columns. Other spellings work too
                (Caption, Channel, Image URL), and columns we do not know are
                left out. Days are written year first, so 01/02 is never
                guessed.
            </p>
        </div>
    );
}
