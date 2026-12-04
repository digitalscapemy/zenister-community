import type { ComponentType, ReactNode } from 'react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsTabsLayout from '@/layouts/settings/tabs-layout';

/**
 * What the browser app (app.tsx) and the server renderer (ssr.tsx) share:
 * the title, how a page is found, which layout wraps it, and the providers
 * around it.
 */
const appName = import.meta.env.VITE_APP_NAME || 'Zenister';

// A title that already names the app (the landing page) is used as-is.
export const title = (value: string) =>
    !value
        ? appName
        : value.includes(appName)
          ? value
          : `${value} - ${appName}`;

type PageModule = { default: unknown };

// The app's pages, and those of the hosted edition when its private
// cloud/ folder is installed (the second glob is empty without it).
const pages = import.meta.glob<PageModule>([
    './pages/**/*.tsx',
    '../../cloud/resources/js/pages/**/*.tsx',
]);

export async function resolve(name: string) {
    const load =
        pages[`./pages/${name}.tsx`] ??
        pages[`../../cloud/resources/js/pages/${name}.tsx`];

    if (!load) {
        throw new Error(`Page not found: ${name}`);
    }

    // Inertia accepts any component; the module's default export is one.
    return (await load()).default as ComponentType;
}

/**
 * What the hosted edition adds (cloud/resources/js/extend.tsx): layouts for
 * its pages, by page name prefix, e.g. `{ 'site/': SiteLayout }`.
 */
type CloudExtension = {
    layouts?: Record<string, ComponentType<{ children?: ReactNode }>>;
};

const cloud: CloudExtension =
    Object.values(
        import.meta.glob<CloudExtension>(
            '../../cloud/resources/js/extend.tsx',
            {
                eager: true,
            },
        ),
    )[0] ?? {};

export function layout(name: string) {
    const cloudLayout = Object.entries(cloud.layouts ?? {}).find(([prefix]) =>
        name.startsWith(prefix),
    )?.[1];

    if (cloudLayout) {
        return cloudLayout;
    }

    switch (true) {
        case name.startsWith('auth/'):
        case name.startsWith('oauth/'):
            return AuthLayout;
        // Settings keep their tabs mounted between screens: only the content changes.
        case name.startsWith('settings/'):
        case name.startsWith('teams/'):
            return [AppLayout, SettingsTabsLayout];
        default:
            return AppLayout;
    }
}

export function withApp(app: ReactNode) {
    return (
        <TooltipProvider delayDuration={0}>
            {app}
            <Toaster />
        </TooltipProvider>
    );
}
