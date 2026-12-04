import { router } from '@inertiajs/react';
import type { PostHog } from 'posthog-js';

/**
 * Product analytics with PostHog, switched on in /admin (Integrations,
 * PostHog). Off, nothing is loaded and nothing is sent.
 *
 * What is sent: page views and clicks, with every text and attribute on the
 * page masked (post text, inbox messages and form values never leave), and
 * the signed-in person by Zenister's internal id only: no name, no email.
 * No session recordings, no surveys, nothing loaded from PostHog's servers
 * (the page's Content-Security-Policy would refuse it anyway).
 */

type AnalyticsProps =
    | { posthog: { key: string; host: string } }
    | null
    | undefined;

type PageProps = {
    analytics?: AnalyticsProps;
    auth?: { user?: { id: number } | null };
    currentTeam?: { id: number } | null;
};

/**
 * An address as PostHog may keep it: no query string or fragment (a reset
 * link's email, an OAuth `code`, a signed link's `signature`) and no
 * segment that looks like a token or an id (a reset token, a ULID).
 */
export function cleanUrl(value: string): string {
    const withoutQuery = value.split(/[?#]/)[0] ?? '';

    return withoutQuery
        .split('/')
        .map((segment, index, all) => {
            // Keep the scheme and host of an absolute address.
            if (/^https?:$/.test(all[0] ?? '') && index < 3) {
                return segment;
            }

            return /[0-9]/.test(segment) && segment.length >= 8
                ? ':id'
                : segment.length >= 24
                  ? ':token'
                  : segment;
        })
        .join('/');
}

/** Every property holding an address, cleaned, also inside `$set` and `$set_once`. */
function cleanProperties(
    properties: Record<string, unknown> | undefined,
): void {
    if (!properties) {
        return;
    }

    for (const [name, value] of Object.entries(properties)) {
        if (
            typeof value === 'string' &&
            /(url|referrer|pathname|href)$/i.test(name)
        ) {
            properties[name] = cleanUrl(value);
        }
    }
}

let client: PostHog | null = null;
let loading: Promise<PostHog | null> | null = null;
let identified: string | null = null;

async function load(
    settings: NonNullable<AnalyticsProps>,
): Promise<PostHog | null> {
    const { default: posthog } = await import('posthog-js');

    posthog.init(settings.posthog.key, {
        api_host: settings.posthog.host,
        defaults: '2025-05-24',
        // Inertia changes pages without a reload: count each one.
        capture_pageview: 'history_change',
        capture_pageleave: true,
        person_profiles: 'identified_only',
        disable_session_recording: true,
        disable_surveys: true,
        disable_external_dependency_loading: true,
        enable_heatmaps: false,
        capture_dead_clicks: false,
        mask_all_text: true,
        mask_all_element_attributes: true,
        respect_dnt: true,
        autocapture: {
            dom_event_allowlist: ['click', 'submit'],
        },
        before_send: (event) => {
            if (event === null) {
                return null;
            }

            cleanProperties(event.properties);
            cleanProperties(event.$set as Record<string, unknown> | undefined);
            cleanProperties(
                event.$set_once as Record<string, unknown> | undefined,
            );

            return event;
        },
    });

    client = posthog;

    return posthog;
}

function sync(props: PageProps): void {
    const settings = props.analytics;

    if (!settings?.posthog?.key) {
        return;
    }

    loading ??= load(settings);

    void loading.then((posthog) => {
        if (posthog === null) {
            return;
        }

        const user = props.auth?.user;
        const id = user ? `user_${user.id}` : null;

        if (id !== null && id !== identified) {
            posthog.identify(id);
            identified = id;
        } else if (id === null && identified !== null) {
            // Signed out: the next person on this browser starts anonymous.
            posthog.reset();
            identified = null;
        }

        posthog.register({ workspace_id: props.currentTeam?.id ?? null });
    });
}

/** Start analytics with the page's settings and follow sign-in and workspace changes. */
export function trackAnalytics(): void {
    router.on('navigate', (event) =>
        sync(event.detail.page.props as PageProps),
    );
}

/** Record a product event by name, when analytics is on. Never pass text people wrote. */
export function capture(
    event: string,
    properties: Record<string, string | number | boolean | null> = {},
): void {
    client?.capture(event, properties);
}
