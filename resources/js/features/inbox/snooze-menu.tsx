import { CalendarClock } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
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
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import { snoozeTime } from './format';

type Choice = { label: string; at: Date };

/** The quick choices, from the clock of whoever is looking. */
function choices(now: Date = new Date()): Choice[] {
    const at = (days: number, hour: number) => {
        const date = new Date(now);

        date.setDate(date.getDate() + days);
        date.setHours(hour, 0, 0, 0);

        return date;
    };

    // Days until the next Monday; a Monday gives the one a week on.
    const toMonday = (8 - now.getDay()) % 7 || 7;
    const list: Choice[] = [
        { label: 'In 3 hours', at: new Date(now.getTime() + 3 * 3600_000) },
        { label: 'Tomorrow morning', at: at(1, 9) },
    ];

    if (toMonday > 1) {
        list.push({ label: 'Next Monday', at: at(toMonday, 9) });
    }

    list.push({ label: 'In a week', at: at(7, 9) });

    return list;
}

/** `2026-11-28T09:00`, in local time, for a `datetime-local` input. */
function localInput(date: Date): string {
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

type Props = {
    /** The button that opens the menu. */
    children: ReactNode;
    /** The moment the conversation should come back, as ISO 8601 in UTC. */
    onSnooze: (until: string) => void;
    disabled?: boolean;
    align?: 'start' | 'end';
};

/**
 * "Snooze": a few quick choices and "Pick a time". A snoozed conversation
 * leaves Open and comes back by itself at that time, or at once when the
 * person writes again.
 */
export function SnoozeMenu({
    children,
    onSnooze,
    disabled = false,
    align = 'end',
}: Props) {
    const [picking, setPicking] = useState(false);
    const [value, setValue] = useState('');
    const moment = value === '' ? null : new Date(value);
    const valid =
        moment !== null &&
        !Number.isNaN(moment.getTime()) &&
        moment.getTime() > Date.now();

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (moment !== null && valid) {
            onSnooze(moment.toISOString());
            setPicking(false);
        }
    };

    return (
        <>
            {/* Not modal: "Pick a time" opens a dialog, and two modal layers fight over the page. */}
            <DropdownMenu modal={false}>
                <DropdownMenuTrigger asChild disabled={disabled}>
                    {children}
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    align={align}
                    className="w-64 rounded-2xl border-white/10 bg-panel-2 p-1.5"
                >
                    {choices().map((choice) => (
                        <DropdownMenuItem
                            key={choice.label}
                            data-test="inbox-snooze-choice"
                            onSelect={() => onSnooze(choice.at.toISOString())}
                            className="justify-between gap-3 rounded-xl px-3 py-2.5 text-[15px]"
                        >
                            {choice.label}
                            <span className="font-mono text-xs text-muted-foreground">
                                {snoozeTime(choice.at.toISOString())}
                            </span>
                        </DropdownMenuItem>
                    ))}
                    <DropdownMenuSeparator className="bg-white/10" />
                    <DropdownMenuItem
                        data-test="inbox-snooze-custom"
                        onSelect={() => {
                            setValue(
                                localInput(new Date(Date.now() + 86_400_000)),
                            );
                            setPicking(true);
                        }}
                        className="gap-2.5 rounded-xl px-3 py-2.5 text-[15px]"
                    >
                        <CalendarClock className="size-4" />
                        Pick a time
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <Dialog open={picking} onOpenChange={setPicking}>
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={submit} className="grid gap-5">
                        <DialogHeader>
                            <DialogTitle>Snooze until</DialogTitle>
                            <DialogDescription>
                                The conversation leaves Open and comes back at
                                this time, or at once when the person writes
                                again.
                            </DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-2">
                            <Label
                                htmlFor="inbox-snooze-until"
                                className="text-[15px]"
                            >
                                Date and time
                            </Label>
                            <input
                                id="inbox-snooze-until"
                                type="datetime-local"
                                data-test="inbox-snooze-input"
                                value={value}
                                min={localInput(new Date())}
                                onChange={(event) =>
                                    setValue(event.target.value)
                                }
                                className="h-12 w-full rounded-2xl border border-white/10 bg-panel-2 px-4 text-[15px] [color-scheme:dark] outline-none focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80"
                                required
                            />
                            {value !== '' && !valid && (
                                <p role="alert" className="text-sm text-bad">
                                    Pick a time in the future.
                                </p>
                            )}
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => setPicking(false)}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={!valid}
                                data-test="inbox-snooze-save"
                            >
                                Snooze
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
