import { createInertiaApp } from '@inertiajs/react';
import { layout, resolve, title, withApp } from '@/inertia-shared';
import { trackAnalytics } from '@/lib/analytics';
import { trackPageWorkspace } from '@/lib/workspace';

trackPageWorkspace();
trackAnalytics();

void createInertiaApp({
    title,
    resolve,
    layout,
    strictMode: true,
    withApp,
    progress: {
        color: '#FF7A45',
    },
});
