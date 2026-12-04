import { router } from '@inertiajs/react';

/**
 * The workspace the page on screen was loaded for. The app's addresses
 * (/app/...) follow the person's current workspace, which another tab or a
 * link can change; every request from this page says which workspace it
 * means, and the server refuses a change made for another one (409,
 * App\Http\Middleware\EnsureTeamMembership).
 */
export const WORKSPACE_HEADER = 'X-Zenister-Workspace';

let pageWorkspace: string | null = null;

export function workspaceHeaders(): Record<string, string> {
    return pageWorkspace === null ? {} : { [WORKSPACE_HEADER]: pageWorkspace };
}

/** Keep track of the page's workspace and send it on every Inertia visit. */
export function trackPageWorkspace(): void {
    router.on('navigate', (event) => {
        const team = event.detail.page.props.currentTeam as
            | { slug?: string }
            | null
            | undefined;

        pageWorkspace = team?.slug ?? null;
    });

    router.on('before', (event) => {
        Object.assign(event.detail.visit.headers, workspaceHeaders());
    });
}
