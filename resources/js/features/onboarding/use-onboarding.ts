import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { isAbort } from '@/features/posts/api';
import { getOnboarding } from './api';
import type { OnboardingState } from './api';

export type Onboarding =
    | { status: 'loading' }
    /** The state could not be read: carry on without the guide. */
    | { status: 'unavailable' }
    | { status: 'ready'; state: OnboardingState };

/** The place last read or saved, per workspace, kept while the app stays open. */
const lastKnown = new Map<string, OnboardingState>();

/**
 * Reads where the person is in the guided start when the component
 * mounts. `setState` takes the answer of a step that was saved or skipped.
 */
export function useOnboarding(): [
    Onboarding,
    (state: OnboardingState) => void,
] {
    // Coming back to Plan shows the last known place at once and checks it
    // quietly, instead of an empty card that then jumps to the guide.
    const key = usePage().props.currentTeam?.slug ?? '';
    const [onboarding, setOnboarding] = useState<Onboarding>(() => {
        const known = lastKnown.get(key);

        return known
            ? { status: 'ready', state: known }
            : { status: 'loading' };
    });

    useEffect(() => {
        const controller = new AbortController();

        getOnboarding(controller.signal)
            .then((state) => {
                const changed =
                    JSON.stringify(state) !==
                    JSON.stringify(lastKnown.get(key));
                lastKnown.set(key, state);

                if (changed) {
                    setOnboarding({ status: 'ready', state });
                }
            })
            .catch((error: unknown) => {
                if (!isAbort(error)) {
                    setOnboarding({ status: 'unavailable' });
                }
            });

        return () => controller.abort();
    }, [key]);

    return [
        onboarding,
        (state) => {
            lastKnown.set(key, state);
            setOnboarding({ status: 'ready', state });
        },
    ];
}
