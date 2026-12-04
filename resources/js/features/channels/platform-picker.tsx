import { ArrowUpRight, Lock, Plus } from 'lucide-react';
import { motion } from 'motion/react';
import { PlatformIcon } from '@/components/zen/platform-icon';
import { fadeUp, lift, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import type { ConnectorPlatform } from '@/types';

type Props = {
    platforms: ConnectorPlatform[];
    /** False when the member may not connect, or the plan's channel limit is reached. */
    canConnect: boolean;
    onPick: (platform: ConnectorPlatform) => void;
};

const order: Record<ConnectorPlatform['availability'], number> = {
    available: 0,
    not_in_plan: 1,
    unavailable: 2,
};

/** All 14 platforms as tiles, connectable ones first. Those that cannot be connected say why. */
export function PlatformPicker({ platforms, canConnect, onPick }: Props) {
    // A stable sort: the catalog's order is kept inside each group.
    const sorted = [...platforms].sort(
        (a, b) => order[a.availability] - order[b.availability],
    );

    return (
        <motion.ul
            variants={stagger}
            className="grid grid-cols-1 gap-3 min-[420px]:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
        >
            {sorted.map((platform) => {
                const available = platform.availability === 'available';
                const enabled = available && canConnect;

                return (
                    <motion.li key={platform.platform} variants={fadeUp}>
                        <motion.button
                            type="button"
                            {...(enabled ? lift : {})}
                            disabled={!enabled}
                            onClick={() => onPick(platform)}
                            data-test={`platform-${platform.platform}`}
                            data-availability={platform.availability}
                            className={cn(
                                'group flex min-h-[76px] w-full items-center gap-3.5 rounded-[20px] border border-white/10 bg-panel/85 p-4 text-left backdrop-blur-xl outline-none focus-visible:ring-2 focus-visible:ring-foreground',
                                enabled
                                    ? 'cursor-pointer hover:border-(--c)/60'
                                    : 'cursor-not-allowed',
                            )}
                        >
                            <PlatformIcon
                                platform={platform.platform}
                                className={cn(
                                    !available && 'opacity-40 grayscale',
                                )}
                            />
                            <span className="min-w-0 flex-1">
                                <b
                                    className={cn(
                                        'block truncate text-[15.5px] font-semibold',
                                        !available && 'text-muted-foreground',
                                    )}
                                >
                                    {platform.name}
                                </b>
                                <span className="block truncate text-[13px] text-muted-foreground">
                                    {platform.availability === 'unavailable' &&
                                        'Not available yet'}
                                    {platform.availability === 'not_in_plan' &&
                                        'Not in your plan · Upgrade to add'}
                                    {available && platform.channel}
                                </span>
                            </span>
                            {enabled && (
                                <Plus className="size-5 shrink-0 text-muted-foreground transition-colors group-hover:text-(--c)" />
                            )}
                            {platform.availability === 'not_in_plan' && (
                                <ArrowUpRight className="size-4 shrink-0 text-warn" />
                            )}
                            {platform.availability === 'unavailable' && (
                                <Lock className="size-4 shrink-0 text-muted-foreground/60" />
                            )}
                        </motion.button>
                    </motion.li>
                );
            })}
        </motion.ul>
    );
}
