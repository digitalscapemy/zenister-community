import { CirclePause } from 'lucide-react';
import { motion } from 'motion/react';
import type { BillingOverPlan } from '@/features/billing/types';
import { fadeUp } from '@/lib/motion';
import { channels, flows } from '@/routes';

type Props = {
    workspace: string;
    overPlan: BillingOverPlan;
};

const count = (n: number, one: string, many: string) =>
    `${n} ${n === 1 ? one : many}`;

/**
 * What this workspace has more of than its plan includes, and what
 * Zenister did about it, one rule each. Shown after a plan ended or was
 * downgraded; renders nothing when the workspace is within its plan.
 */
export function OverPlanNotice({ workspace: _workspace, overPlan }: Props) {
    const { channels: ch, flows: fl, members, posts } = overPlan;

    const lines: {
        key: string;
        text: string;
        link?: { label: string; url: string };
    }[] = [];

    if (ch.paused > 0) {
        lines.push({
            key: 'channels',
            text: `${count(ch.paused, 'channel is', 'channels are')} paused. Your plan includes ${ch.allowed ?? 0}; the ones connected first were kept. Posts scheduled for a paused channel wait and go out when it is resumed. You choose which to keep: pause or disconnect an active channel, then resume another.`,
            link: {
                label: 'Open Channels',
                url: channels().url,
            },
        });
    }

    if (posts.held > 0) {
        lines.push({
            key: 'posts',
            text: `${count(posts.held, 'scheduled post is', 'scheduled posts are')} on hold (one is counted per channel a post goes to). Your plan includes ${posts.allowed ?? 0} a month; what was already published counts first, then scheduled posts in the order of their time. Held posts keep their time and go out as soon as the plan has room.`,
        });
    }

    if (fl.switched_off > 0) {
        lines.push({
            key: 'flows',
            text: `${count(fl.switched_off, 'flow was', 'flows were')} switched off. Your plan includes ${count(fl.allowed ?? 0, 'active flow', 'active flows')}; the ones created first stayed on. Flows are not switched back on by themselves: switch on the ones you want while there is room.`,
            link: { label: 'Open Flows', url: flows().url },
        });
    }

    if (members.over > 0) {
        lines.push({
            key: 'members',
            text: `This workspace has ${count(members.used, 'member', 'members')} and your plan includes ${members.allowed ?? 0}. Everyone keeps their access. Nobody new can be invited, and open invitations cannot be accepted, until there is room.`,
        });
    }

    if (lines.length === 0) {
        return null;
    }

    return (
        <motion.div
            variants={fadeUp}
            role="status"
            data-test="billing-over-plan"
            className="flex flex-col gap-4 rounded-[22px] border border-warn/40 bg-warn/10 p-5 backdrop-blur-xl sm:flex-row sm:p-6"
        >
            <CirclePause aria-hidden className="size-6 shrink-0 text-warn" />
            <div className="min-w-0 flex-1">
                <p className="text-[17px] leading-snug font-semibold text-pretty text-warn">
                    This workspace has more than its plan includes
                </p>
                <p className="mt-1 text-[15px] text-pretty text-muted-foreground">
                    Nothing was deleted. Here is what is paused or waiting, and
                    it all comes back when you{' '}
                    <a
                        href="#plans"
                        data-test="billing-over-plan-upgrade"
                        className="font-semibold text-foreground underline underline-offset-4 outline-none hover:text-primary focus-visible:ring-2 focus-visible:ring-foreground"
                    >
                        upgrade the plan
                    </a>
                    .
                </p>
                <ul className="mt-3 grid gap-2.5">
                    {lines.map((line) => (
                        <li
                            key={line.key}
                            data-test="billing-over-plan-line"
                            data-kind={line.key}
                            className="text-[15px] text-pretty text-foreground/90"
                        >
                            {line.text}
                            {line.link && (
                                <>
                                    {' '}
                                    <a
                                        href={line.link.url}
                                        className="font-semibold text-foreground underline underline-offset-4 outline-none hover:text-primary focus-visible:ring-2 focus-visible:ring-foreground"
                                    >
                                        {line.link.label}
                                    </a>
                                </>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
        </motion.div>
    );
}
