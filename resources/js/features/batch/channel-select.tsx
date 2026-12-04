import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { cn } from '@/lib/utils';
import type { ComposerChannel } from '@/types';

type Props = {
    channels: ComposerChannel[];
    /** The chosen channel IDs. */
    value: string[];
    /** Called once, when the menu closes with a different choice. */
    onChange: (ids: string[]) => void;
    /** Shown when nothing is chosen. */
    placeholder: string;
    /** Channels shown dimmed when nothing is chosen: what the row falls back to. */
    fallback?: string[];
    label: string;
    disabled?: boolean;
    invalid?: boolean;
    size?: 'cell' | 'field';
    test?: string;
};

const same = (a: string[], b: string[]) =>
    a.length === b.length && a.every((id) => b.includes(id));

/**
 * Pick channels from a menu. The choice is handed over when the menu
 * closes, so ticking four channels is one change, not four.
 */
export function ChannelSelect({
    channels,
    value,
    onChange,
    placeholder,
    fallback = [],
    label,
    disabled = false,
    invalid = false,
    size = 'cell',
    test,
}: Props) {
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState<string[]>(value);

    const shownIds = open ? draft : value;
    const inherited = shownIds.length === 0 && fallback.length > 0;
    const shown = channels.filter((channel) =>
        (inherited ? fallback : shownIds).includes(channel.id),
    );
    // A channel that was disconnected since: still counted, so it can be seen and removed.
    const unknown = (inherited ? fallback : shownIds).length - shown.length;

    const toggle = (id: string, checked: boolean) =>
        setDraft((current) =>
            checked
                ? [...current.filter((other) => other !== id), id]
                : current.filter((other) => other !== id),
        );

    return (
        <DropdownMenu
            open={open}
            onOpenChange={(next) => {
                if (next) {
                    setDraft(value);
                } else if (!same(draft, value)) {
                    // Keep the order the channels are listed in.
                    onChange(
                        channels
                            .filter((channel) => draft.includes(channel.id))
                            .map((channel) => channel.id)
                            .filter(
                                (id, index, all) => all.indexOf(id) === index,
                            ),
                    );
                }

                setOpen(next);
            }}
        >
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    disabled={disabled}
                    aria-label={label}
                    aria-invalid={invalid || undefined}
                    data-test={test}
                    className={cn(
                        'flex w-full min-w-0 items-center gap-2 border border-white/10 bg-panel-2 text-left outline-none hover:bg-accent focus-visible:border-foreground focus-visible:ring-2 focus-visible:ring-foreground/80 disabled:opacity-60 disabled:hover:bg-panel-2 aria-invalid:border-bad',
                        size === 'cell'
                            ? 'h-9 rounded-xl px-2.5 text-sm'
                            : 'h-11 rounded-full px-4 text-[15px] font-semibold',
                    )}
                >
                    {shown.length === 0 && unknown === 0 ? (
                        <span className="min-w-0 flex-1 truncate text-muted-foreground">
                            {placeholder}
                        </span>
                    ) : (
                        <>
                            <span
                                className={cn(
                                    'flex shrink-0 items-center',
                                    inherited && 'opacity-55',
                                )}
                            >
                                {shown.slice(0, 4).map((channel, index) => (
                                    <PlatformIcon
                                        key={channel.id}
                                        platform={channel.platform}
                                        size="sm"
                                        className={cn(
                                            'rounded-full ring-2 ring-panel-2',
                                            index > 0 && '-ml-1.5',
                                        )}
                                    />
                                ))}
                            </span>
                            <span
                                className={cn(
                                    'min-w-0 flex-1 truncate',
                                    inherited && 'text-muted-foreground',
                                )}
                            >
                                {shown.length === 1 && unknown === 0
                                    ? shown[0].name
                                    : `${shown.length + unknown} channels`}
                            </span>
                        </>
                    )}
                    <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="max-h-80 min-w-64 overflow-y-auto"
            >
                <DropdownMenuLabel className="text-[13px] font-medium text-muted-foreground">
                    {label}
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {channels.length === 0 && (
                    <p className="px-2 py-3 text-sm text-muted-foreground">
                        No channels are connected yet.
                    </p>
                )}
                {channels.map((channel) => (
                    <DropdownMenuCheckboxItem
                        key={channel.id}
                        checked={draft.includes(channel.id)}
                        onCheckedChange={(checked) =>
                            toggle(channel.id, checked === true)
                        }
                        // Stay open: people pick several.
                        onSelect={(event) => event.preventDefault()}
                        className="min-h-10 gap-2.5 text-[15px]"
                    >
                        <PlatformIcon platform={channel.platform} size="sm" />
                        <span className="min-w-0 flex-1 truncate">
                            {channel.name}
                        </span>
                        <span className="shrink-0 text-xs text-muted-foreground">
                            {channel.platform_name}
                        </span>
                    </DropdownMenuCheckboxItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
