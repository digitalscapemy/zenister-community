import { request } from '@/features/posts/api';
import { finish, show, skip, workspace } from '@/routes/onboarding';

/** Mirrors `App\Onboarding\OnboardingStep`. */
export type OnboardingStep = 'channel' | 'post' | 'done';

/** Where the person is in the guided start, from `App\Onboarding\Onboarding::state()`. */
export type OnboardingState = {
    step: OnboardingStep;
    /** True once the guide was completed or closed: it is not shown again. */
    finished: boolean;
    workspace: { name: string; slug: string; timezone: string } | null;
};

export function getOnboarding(signal?: AbortSignal): Promise<OnboardingState> {
    return request<OnboardingState>(show(), undefined, signal);
}

export function saveWorkspace(
    name: string,
    timezone: string,
): Promise<OnboardingState> {
    return request<OnboardingState>(workspace(), { name, timezone });
}

export function skipStep(step: OnboardingStep): Promise<OnboardingState> {
    return request<OnboardingState>(skip(), { step });
}

export function finishOnboarding(): Promise<OnboardingState> {
    return request<OnboardingState>(finish());
}
