import { CirclePause } from 'lucide-react';
import { motion } from 'motion/react';
import { isPausedForPlan } from '@/features/channels/status';
import { fadeUp } from '@/lib/motion';
import { show as billing } from '@/routes/billing';
import type { Channel, ChannelLimit } from '@/types';

type Props = {
    channels: Channel[];
    limit: ChannelLimit;
    workspace: string;
    canManage: boolean;
};

/**
 * Shown on the Channels screen when the workspace has more channels than
 * its plan includes (a plan ended or was downgraded): which ones were
 * paused, what happens to their posts, and how to keep a different one.
 * Renders nothing when no channel is paused for the plan.
 */
export function PlanPausedNotice({
    channels,
    limit,
    workspace,
    canManage,
}: Props) {
    const paused = channels.filter(isPausedForPlan);

    if (paused.length === 0 || limit.allowed === null) {
        return null;
    }

    const names =
        paused.length <= 3
            ? paused.map((channel) => channel.name).join(', ')
            : `${paused
                  .slice(0, 3)
                  .map((channel) => channel.name)
                  .join(', ')} and ${paused.length - 3} more`;

    return (
        <motion.div
            variants={fadeUp}
            role="status"
            data-test="channels-plan-paused"
            className="mb-6 flex flex-col gap-4 rounded-[22px] border border-warn/40 bg-warn/10 p-5 backdrop-blur-xl sm:flex-row sm:items-start sm:p-6"
        >
            <CirclePause aria-hidden className="size-6 shrink-0 text-warn" />
            <div className="min-w-0 flex-1">
                <p className="text-[17px] leading-snug font-semibold text-pretty text-warn">
                    {paused.length === 1
                        ? '1 channel is paused'
                        : `${paused.length} channels are paused`}{' '}
                    because your plan includes{' '}
                    {limit.allowed === 1
                        ? '1 channel'
                        : `${limit.allowed} channels`}
                </p>
                <p className="mt-1 max-w-[70ch] text-[15px] text-pretty text-muted-foreground">
                    Paused: {names}. The channels you connected first were kept.
                    Nothing was deleted: the posts scheduled for a paused
                    channel wait, and go out when the channel is resumed.
                </p>
                {canManage && (
                    <p className="mt-2 max-w-[70ch] text-[15px] text-pretty text-muted-foreground">
                        To keep a different channel, pause or disconnect one
                        that is active, then resume the one you want. Upgrading
                        the plan resumes them all.
                    </p>
                )}
            </div>
            {canManage && (
                <a
                    href={`${billing(workspace).url}#plans`}
                    data-test="channels-plan-paused-upgrade"
                    className="inline-flex h-10 shrink-0 items-center rounded-full border border-warn/40 px-4 text-sm font-semibold text-foreground outline-none hover:bg-warn/10 focus-visible:ring-2 focus-visible:ring-foreground"
                >
                    See plans
                </a>
            )}
        </motion.div>
    );
}
