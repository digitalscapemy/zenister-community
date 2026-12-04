import { CalendarRange, Check, ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { PRESETS, dayLabel, presetStart, todayIn } from './format';
import type { InsightsHistory, InsightsRange, RangePreset } from './types';

type Props = {
    range: InsightsRange;
    /** The longest range the server answers, in days. */
    maxDays: number;
    /** How far back the plan shows: presets and dates before it are not offered. */
    history?: InsightsHistory;
    onPreset: (preset: RangePreset) => void;
    onCustom: (from: string, to: string) => void;
};

const dayMs = 86_400_000;

function daysBetween(from: string, to: string): number {
    return (
        Math.round(
            (Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) /
                dayMs,
        ) + 1
    );
}

/** The days the screen covers: five presets, or two dates of your own. */
export function RangePicker({
    range,
    maxDays,
    history,
    onPreset,
    onCustom,
}: Props) {
    const [open, setOpen] = useState(false);
    const [from, setFrom] = useState(range.from);
    const [to, setTo] = useState(range.to);

    const preset = PRESETS.find((item) => item.value === range.preset);
    const length = from && to ? daysBetween(from, to) : 0;
    const earliest = history?.earliest ?? null;
    const today = todayIn(range.timezone);
    const plan =
        earliest && history?.days
            ? `Your plan shows the last ${history.days} days, back to ${dayLabel(earliest)}.`
            : null;
    const problem =
        !from || !to
            ? 'Pick both dates.'
            : length < 1
              ? 'The first day has to come before the last.'
              : length > maxDays
                ? `Pick ${maxDays} days or fewer.`
                : earliest && from < earliest
                  ? `${plan} Upgrade to look further back.`
                  : null;

    /** A preset that starts before the plan's history would only be refused. */
    const beyond = (value: RangePreset): boolean => {
        const start = presetStart(value, today);

        return earliest !== null && start !== null && start < earliest;
    };

    return (
        <DropdownMenu
            open={open}
            onOpenChange={(next) => {
                setOpen(next);

                if (next) {
                    setFrom(range.from);
                    setTo(range.to);
                }
            }}
        >
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    data-test="insights-range"
                    className="flex h-12 items-center gap-2 rounded-full border border-white/10 bg-panel-2 px-4 text-[15px] font-semibold outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    <CalendarRange className="size-4 text-muted-foreground" />
                    {preset
                        ? preset.label
                        : `${dayLabel(range.from)} – ${dayLabel(range.to)}`}
                    <ChevronDown className="size-4 text-muted-foreground" />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="min-w-72 p-2">
                {PRESETS.map((item) => (
                    <DropdownMenuItem
                        key={item.value}
                        disabled={beyond(item.value)}
                        data-test={`insights-preset-${item.value}`}
                        className="min-h-10 justify-between rounded-lg text-[15px]"
                        onSelect={() => onPreset(item.value)}
                    >
                        {item.label}
                        {beyond(item.value) ? (
                            <span className="text-xs font-semibold">
                                Not in your plan
                            </span>
                        ) : (
                            range.preset === item.value && (
                                <Check className="size-4" />
                            )
                        )}
                    </DropdownMenuItem>
                ))}
                <DropdownMenuSeparator />
                <form
                    className="grid gap-3 p-2"
                    onKeyDown={(event) => event.stopPropagation()}
                    onSubmit={(event) => {
                        event.preventDefault();

                        if (!problem) {
                            onCustom(from, to);
                            setOpen(false);
                        }
                    }}
                >
                    <p className="text-xs font-semibold text-muted-foreground">
                        Your own dates
                    </p>
                    <div className="grid grid-cols-2 gap-2">
                        <label className="grid gap-1 text-xs text-muted-foreground">
                            From
                            <input
                                type="date"
                                value={from}
                                min={earliest ?? undefined}
                                max={to || undefined}
                                onChange={(event) =>
                                    setFrom(event.target.value)
                                }
                                className="h-10 rounded-lg border border-white/10 bg-panel-2 px-2 text-sm text-foreground outline-none focus-visible:border-foreground"
                            />
                        </label>
                        <label className="grid gap-1 text-xs text-muted-foreground">
                            To
                            <input
                                type="date"
                                value={to}
                                min={from || earliest || undefined}
                                max={today}
                                onChange={(event) => setTo(event.target.value)}
                                className="h-10 rounded-lg border border-white/10 bg-panel-2 px-2 text-sm text-foreground outline-none focus-visible:border-foreground"
                            />
                        </label>
                    </div>
                    {problem && (from !== range.from || to !== range.to) && (
                        <p role="alert" className="text-xs text-bad">
                            {problem}
                        </p>
                    )}
                    <Button
                        type="submit"
                        size="sm"
                        variant="secondary"
                        disabled={problem !== null}
                    >
                        Show these days
                    </Button>
                    {plan && (
                        <p
                            data-test="insights-history-limit"
                            className="text-xs text-muted-foreground"
                        >
                            {plan}
                        </p>
                    )}
                </form>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
