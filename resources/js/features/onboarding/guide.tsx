import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Panel } from '@/components/zen/panel';
import { ease, spring } from '@/lib/motion';
import { channels } from '@/routes';
import { create as newPost } from '@/routes/posts';
import { finishOnboarding, saveWorkspace, skipStep } from './api';
import type { OnboardingState, OnboardingStep } from './api';

type Props = {
    state: OnboardingState;
    /** Slug of the workspace Plan is showing. */
    workspace: string;
    /** Whether the member may write posts. */
    canWrite: boolean;
    onChange: (state: OnboardingState) => void;
};

/** The things to do, in order. `done` is the closing card after them. */
const STEPS: OnboardingStep[] = ['channel', 'post'];

function deviceTimezone(): string {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone;
    } catch {
        return '';
    }
}

const copy: Record<
    OnboardingStep,
    { lead: string; accent: string; body: string }
> = {
    channel: {
        lead: 'Connect your first',
        accent: 'channel',
        body: 'Pick from 14 platforms. Most connect in under a minute, and you can add the rest later.',
    },
    post: {
        lead: 'Write your first',
        accent: 'post',
        body: 'Write it once, then adjust it per channel. It saves as a draft while you type, so nothing goes out until you say so.',
    },
    done: {
        lead: 'You are',
        accent: 'all set',
        body: 'That was the tour. Channels, the timezone and the workspace name can all be changed later in Settings.',
    },
};

const primary =
    'inline-flex h-11 items-center gap-1.5 rounded-full bg-primary px-5 text-[15px] font-semibold text-primary-foreground transition-transform outline-none hover:scale-[1.03] focus-visible:ring-2 focus-visible:ring-foreground active:scale-95 disabled:pointer-events-none disabled:opacity-60';

const quiet =
    'inline-flex h-11 items-center rounded-full px-3 text-[15px] font-medium text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-foreground disabled:pointer-events-none disabled:opacity-60';

/**
 * The guided start on Plan: one step at a time, with a way to skip the
 * step and a way to close the guide. The server remembers the place
 * (`App\Onboarding\Onboarding`), so it resumes where the person left off.
 */
export function OnboardingGuide({ state, canWrite, onChange }: Props) {
    const [busy, setBusy] = useState(false);
    const { step } = state;

    // A new workspace starts on UTC. Naming it is no longer a step, so it
    // takes this device's timezone quietly (changeable in Settings). It does
    // nothing for someone who may not change the workspace.
    useEffect(() => {
        const here = deviceTimezone();
        const current = state.workspace;

        if (current && current.timezone === 'UTC' && here && here !== 'UTC') {
            saveWorkspace(current.name, here).catch(() => {});
        }
        // Once per guide, not on every step.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const index = STEPS.indexOf(step);
    const text = copy[step];

    const run = async (action: () => Promise<OnboardingState>) => {
        setBusy(true);

        try {
            onChange(await action());
        } catch {
            // Skipping is a convenience: when it cannot be saved, stay on the step.
        } finally {
            setBusy(false);
        }
    };

    const skip = (
        <button
            type="button"
            disabled={busy}
            data-test="onboarding-skip"
            onClick={() => void run(() => skipStep(step))}
            className={quiet}
        >
            Skip this step
        </button>
    );

    let actions: ReactNode;

    if (step === 'channel') {
        actions = (
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <Link href={channels().url} className={primary}>
                    Go to Channels
                    <ArrowRight className="size-4" />
                </Link>
                {skip}
            </div>
        );
    } else if (step === 'post') {
        actions = (
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                {canWrite && (
                    <Link href={newPost().url} className={primary}>
                        Write a post
                        <ArrowRight className="size-4" />
                    </Link>
                )}
                {skip}
            </div>
        );
    } else {
        actions = (
            <button
                type="button"
                disabled={busy}
                data-test="onboarding-finish"
                onClick={() => void run(finishOnboarding)}
                className={primary}
            >
                Done
            </button>
        );
    }

    return (
        <Panel
            data-test="plan-get-started"
            data-onboarding-step={step}
            className="p-6 sm:p-7"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                    <p className="text-xs font-semibold tracking-[0.08em] text-plan uppercase">
                        Start here
                    </p>
                    {index >= 0 && (
                        <div
                            role="img"
                            aria-label={`Step ${index + 1} of ${STEPS.length}`}
                            className="flex items-center gap-1.5"
                        >
                            {STEPS.map((name, position) => (
                                <span
                                    key={name}
                                    className="relative h-1.5 w-1.5 rounded-full bg-white/20"
                                >
                                    {position === index && (
                                        <motion.span
                                            layoutId="onboarding-dot"
                                            transition={spring}
                                            className="absolute -inset-x-1.5 inset-y-0 rounded-full bg-plan"
                                        />
                                    )}
                                </span>
                            ))}
                            <span className="ml-2 font-mono text-xs text-muted-foreground">
                                {index + 1} of {STEPS.length}
                            </span>
                        </div>
                    )}
                </div>
            </div>

            <AnimatePresence mode="wait" initial={false}>
                <motion.div
                    key={step}
                    initial={{ opacity: 0, x: 16 }}
                    animate={{ opacity: 1, x: 0 }}
                    exit={{ opacity: 0, x: -16 }}
                    transition={ease}
                    className="mt-4 flex flex-col gap-5"
                >
                    <div className="flex flex-col gap-2">
                        <h2 className="font-display text-[clamp(1.75rem,4vw,2.5rem)] leading-[1.02] font-extrabold tracking-[-0.03em] text-balance">
                            {text.lead}{' '}
                            <span className="text-plan">{text.accent}</span>
                        </h2>
                        <p className="max-w-[58ch] text-[15px] text-muted-foreground">
                            {text.body}
                        </p>
                    </div>
                    {actions}
                </motion.div>
            </AnimatePresence>
        </Panel>
    );
}
