import { createInertiaApp } from '@inertiajs/react';
import { layout, resolve, title, withApp } from '@/inertia-shared';

/**
 * Server rendering of the public site (`pnpm run build:ssr`, served by
 * `php artisan inertia:start-ssr`). Only pages from App\Http\Controllers\Site
 * are sent here (AppServiceProvider::configureSsr), so crawlers that do not
 * run JavaScript still get the full text, headings and links.
 */
void createInertiaApp({
    title,
    resolve,
    layout,
    withApp,
});
