import type { ReactNode } from 'react';

export type AppLayoutProps = {
    children: ReactNode;
};

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
    /** A button on the toast that opens a page, e.g. "See plans" when a plan limit was reached. */
    action?: { label: string; url: string };
};

export type AuthLayoutProps = {
    children?: ReactNode;
    name?: string;
    /** Headline text shown in the normal colour. */
    title?: string;
    /** Rest of the headline, shown in the accent colour. */
    accent?: string;
    description?: string;
};
