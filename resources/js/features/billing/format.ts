import type { BillingInterval } from '@/features/billing/types';
import type {
    EntitlementFeatureKey,
    EntitlementLimitKey,
} from '@/types/entitlements';

/** Minor units as money: `4900, 'MYR'` is "RM 49.00". */
export function money(minor: number, currency: string): string {
    const sign = minor < 0 ? '-' : '';
    const absolute = Math.abs(minor);
    const whole = Math.floor(absolute / 100).toLocaleString('en-US');
    const amount = `${whole}.${String(absolute % 100).padStart(2, '0')}`;

    switch (currency.toUpperCase()) {
        case 'MYR':
            return `${sign}RM ${amount}`;
        case 'USD':
            return `${sign}$${amount}`;
        default:
            return `${sign}${currency.toUpperCase()} ${amount}`;
    }
}

/** Money without ".00", for big price figures. */
export function price(minor: number, currency: string): string {
    return money(minor, currency).replace(/\.00$/, '');
}

export function perInterval(interval: BillingInterval): string {
    return interval === 'year' ? 'per year' : 'per month';
}

/** "14 March 2027". */
export function day(iso: string | null): string {
    if (!iso) {
        return '';
    }

    return new Date(iso).toLocaleDateString('en-GB', {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    });
}

/** Whole days from now until a moment, never below 0. */
export function daysUntil(iso: string | null): number {
    if (!iso) {
        return 0;
    }

    return Math.max(
        0,
        Math.ceil((new Date(iso).getTime() - Date.now()) / 86_400_000),
    );
}

export function inDays(iso: string | null): string {
    const days = daysUntil(iso);

    if (days === 0) {
        return 'today';
    }

    return days === 1 ? 'in 1 day' : `in ${days} days`;
}

export const limitLabels: Record<EntitlementLimitKey, string> = {
    channels: 'Channels',
    members: 'Team members',
    posts_per_month: 'Posts this month',
    media_storage_bytes: 'Media storage',
    active_flows: 'Active flows',
    api_calls_per_month: 'API calls this month',
};

/** The same limits, worded as what a plan includes. */
export const planLimitLabels: Record<EntitlementLimitKey, string> = {
    channels: 'channels',
    members: 'team members',
    posts_per_month: 'posts a month',
    media_storage_bytes: 'media storage',
    active_flows: 'active flows',
    api_calls_per_month: 'API calls a month',
};

export const featureLabels: Record<EntitlementFeatureKey, string> = {
    inbox: 'Inbox',
    insights: 'Insights',
    api: 'API and webhooks',
    mcp: 'MCP for AI tools',
};

/** A limit value for people: bytes become GB, the rest gets separators. */
export function amount(key: EntitlementLimitKey, value: number): string {
    if (key !== 'media_storage_bytes') {
        return value.toLocaleString('en-US');
    }

    const gigabytes = value / 1024 ** 3;

    if (gigabytes >= 1 || value === 0) {
        return `${Number(gigabytes.toFixed(gigabytes >= 10 ? 0 : 1))} GB`;
    }

    return `${Math.max(1, Math.round(value / 1024 ** 2))} MB`;
}

/** A saved payment method in a few words: "Visa ending 4242". */
export function methodLabel(method: {
    type: string | null;
    brand: string | null;
    last_four: string | null;
}): string {
    const brand = method.brand
        ? method.brand.charAt(0).toUpperCase() + method.brand.slice(1)
        : null;

    if (method.type === 'fpx') {
        return 'FPX online banking';
    }

    if (method.type === 'ewallet') {
        return brand ? `${brand} e-wallet` : 'E-wallet';
    }

    if (method.last_four) {
        return `${brand ?? 'Card'} ending ${method.last_four}`;
    }

    return brand ?? 'Card';
}
