import { Link } from '@inertiajs/react';
import { ArrowRight, Check } from 'lucide-react';
import { motion } from 'motion/react';
import { Panel } from '@/components/zen/panel';
import { OnboardingGuide } from '@/features/onboarding/guide';
import { useOnboarding } from '@/features/onboarding/use-onboarding';
import { fadeUp, stagger } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { channels } from '@/routes';
import { create as newPost } from '@/routes/posts';

type Props = {
    workspace: string;
    connectedChannels: number;
    /** Whether the member may write posts. */
    canWrite: boolean;
};

/**
 * The first-run state of Plan. A person who has not been through the guided
 * start gets it here, one step at a time (`features/onboarding`); after it
 * is finished or closed, the plain three-step checklist takes its place.
 */
export function GetStarted(props: Props) {
    const [onboarding, setOnboarding] = useOnboarding();

    if (onboarding.status === 'loading') {
        // Holds the space while the place in the guide is read, so nothing jumps.
        return (
            <Panel
                data-test="plan-get-started"
                aria-busy
                className="min-h-[17rem] p-6 sm:p-7"
            />
        );
    }

    if (onboarding.status === 'ready' && !onboarding.state.finished) {
        return (
            <OnboardingGuide
                state={onboarding.state}
                workspace={props.workspace}
                canWrite={props.canWrite}
                onChange={setOnboarding}
            />
        );
    }

    return <Checklist {...props} />;
}

/** Three steps, the next one to do highlighted. */
function Checklist({
    workspace: _workspace,
    connectedChannels,
    canWrite,
}: Props) {
    const steps = [
        connectedChannels > 0
            ? {
                  title:
                      connectedChannels === 1
                          ? '1 channel connected'
                          : `${connectedChannels} channels connected`,
                  body: 'Done. Add more or check their health any time.',
                  href: channels().url,
                  cta: 'Manage channels',
              }
            : {
                  title: 'Connect your first channel',
                  body: 'Pick from 14 platforms. Most connect in under a minute.',
                  href: channels().url,
                  cta: 'Go to Channels',
              },
        {
            title: 'Write a post',
            body: 'Write it once, then adjust it per channel. It saves as a draft while you type.',
            href: canWrite ? newPost().url : undefined,
            cta: 'Write a post',
        },
        {
            title: 'Schedule it',
            body: 'Pick a day and a time. Zenister publishes it for you.',
        },
    ];

    // The first step that is not done yet is the one to do now.
    const current = connectedChannels > 0 ? 1 : 0;

    return (
        <Panel data-test="plan-get-started" className="p-6 sm:p-7">
            <p className="text-xs font-semibold tracking-[0.08em] text-plan uppercase">
                Start here
            </p>
            <h2 className="mt-2 max-w-[22ch] font-display text-[clamp(1.5rem,3vw,2rem)] leading-[1.1] font-extrabold tracking-[-0.02em] text-balance">
                Three steps to your first post that publishes itself
            </h2>
            <motion.ol
                variants={stagger}
                className="mt-6 grid gap-3 md:grid-cols-3"
            >
                {steps.map((step, index) => (
                    <motion.li
                        key={step.title}
                        variants={fadeUp}
                        className={cn(
                            'flex flex-col gap-2 rounded-2xl border border-white/10 bg-panel-2 p-4',
                            index === current && 'border-plan/60',
                        )}
                    >
                        <span
                            className={cn(
                                'grid size-7 place-items-center rounded-full text-xs font-semibold',
                                index === current &&
                                    'bg-plan text-primary-foreground',
                                index < current && 'bg-ok/15 text-ok',
                                index > current &&
                                    'bg-white/10 text-muted-foreground',
                            )}
                        >
                            {index < current ? (
                                <Check className="size-4" />
                            ) : (
                                index + 1
                            )}
                        </span>
                        <b className="text-[15px] font-semibold">
                            {step.title}
                        </b>
                        <p className="text-sm text-muted-foreground">
                            {step.body}
                        </p>
                        {step.href && (
                            <Link
                                href={step.href}
                                className={cn(
                                    'mt-auto inline-flex h-10 items-center gap-1.5 self-start rounded-full px-4 text-sm font-semibold transition-transform outline-none hover:scale-[1.03] focus-visible:ring-2 focus-visible:ring-foreground active:scale-95',
                                    index === current
                                        ? 'bg-primary text-primary-foreground'
                                        : 'border border-white/10 bg-white/5 text-foreground',
                                )}
                            >
                                {step.cta}
                                <ArrowRight className="size-4" />
                            </Link>
                        )}
                    </motion.li>
                ))}
            </motion.ol>
        </Panel>
    );
}
