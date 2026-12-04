import type { Auth, SocialProvider } from '@/types/auth';
import type { EntitlementsSummary } from '@/types/entitlements';
import type { Team, TeamPermission } from '@/types/teams';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            /** Product analytics settings, or null when switched off in /admin. */
            analytics: { posthog: { key: string; host: string } } | null;
            /** Sign-in providers that are switched on, for the "Continue with" buttons. */
            socialProviders: SocialProvider[];
            /** The current workspace. */
            currentTeam: Team | null;
            /** Every workspace the user belongs to. */
            teams: Team[];
            /** What the user may do in the current workspace. Prefer `useCan()`. */
            permissions: TeamPermission[];
            /** Open conversations with something unread, for the badge on the navigation rail. Null = no badge (no inbox in the plan, or not for this role). */
            inboxUnread: number | null;
            /** Unread notifications of the signed-in person, for the bell on the navigation rail. */
            notificationsUnread: number;
            /** Optional prop: only present after requesting it, e.g. `router.reload({ only: ['entitlements'] })`. */
            entitlements?: EntitlementsSummary | null;
            [key: string]: unknown;
        };
    }
}
