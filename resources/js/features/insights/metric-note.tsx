import { Info } from 'lucide-react';
import { cn } from '@/lib/utils';

type Props = {
    /** What the number really is: "Video views". */
    note: string | null;
    /** The longer story behind a short note, said on hover and to screen readers. */
    detail?: string;
    className?: string;
};

/**
 * Sits right under a number whose column name is not what the platform
 * counted. A few words are printed; a longer explanation becomes an info
 * mark that says it on hover and to screen readers.
 */
export function MetricNote({ note, detail, className }: Props) {
    if (!note) {
        return null;
    }

    if (detail) {
        return (
            <span
                data-test="metric-note"
                title={detail}
                className={cn(
                    'inline-flex items-center gap-1 font-sans text-[11px] leading-tight font-medium tracking-normal text-muted-foreground',
                    className,
                )}
            >
                <Info aria-hidden className="size-3 shrink-0" />
                {note}
                <span className="sr-only">: {detail}</span>
            </span>
        );
    }

    if (note.length <= 24) {
        return (
            <span
                data-test="metric-note"
                className={cn(
                    'block font-sans text-[11px] leading-tight font-medium tracking-normal text-muted-foreground',
                    className,
                )}
            >
                {note}
            </span>
        );
    }

    return (
        <span
            data-test="metric-note"
            title={note}
            className={cn(
                'inline-flex items-center gap-1 font-sans text-[11px] leading-tight font-medium tracking-normal text-muted-foreground',
                className,
            )}
        >
            <Info aria-hidden className="size-3 shrink-0" />
            <span aria-hidden>Note</span>
            <span className="sr-only">{note}</span>
        </span>
    );
}
