import type {
    EntitlementFeatureKey,
    EntitlementLimitKey,
    EntitlementsSummary,
} from '@/types/entitlements';

export type BillingInterval = 'month' | 'year';

/** Where a workspace stands, as the billing screen words it. */
export type BillingState =
    | 'free'
    | 'trialing'
    | 'active'
    | 'past_due'
    | 'canceling'
    | 'comped';

export type BillingGateway = {
    key: 'stripe' | 'chip';
    label: string;
    description: string;
};

export type BillingPrice = {
    id: string;
    currency: string;
    interval: BillingInterval;
    /** Minor units (sen, cents). */
    amount_minor: number;
    tax_inclusive: boolean;
};

export type BillingPlan = {
    id: string;
    key: string;
    name: string;
    description: string | null;
    tier: number;
    is_default: boolean;
    is_current: boolean;
    /** False for a plan that is no longer sold but the workspace is still on. */
    is_offered: boolean;
    /** Trial days this workspace would get, `null` when it gets none. */
    trial_days: number | null;
    /** `null` means unlimited. */
    limits: Record<EntitlementLimitKey, number | null>;
    features: Record<EntitlementFeatureKey, boolean>;
    prices: BillingPrice[];
};

export type BillingInvoice = {
    id: string;
    number: string;
    issued_at: string | null;
    currency: string;
    total_minor: number;
    tax_minor: number;
    status: 'draft' | 'open' | 'paid' | 'void' | 'uncollectible' | 'refunded';
    status_label: string;
    /** The printable page. */
    url: string;
    /** The same page, opening the print window at once ("Save as PDF"). */
    pdf_url: string;
    /** The gateway's own invoice page, where it has one. */
    hosted_url: string | null;
};

export type BillingSubscription = {
    state: BillingState;
    plan: { id: string; key: string; name: string; tier: number } | null;
    is_paid: boolean;
    price_id: string | null;
    interval: BillingInterval | null;
    currency: string | null;
    amount_minor: number | null;
    gateway: 'stripe' | 'chip' | null;
    gateway_label: string | null;
    /** True when the gateway has its own self-service page (Stripe). */
    has_portal: boolean;
    trial_ends_at: string | null;
    current_period_end: string | null;
    grace_ends_at: string | null;
    next_retry_at: string | null;
    /** A downgrade waiting for the period to end. */
    pending: {
        plan: string;
        interval: BillingInterval;
        amount_minor: number;
        currency: string;
    } | null;
    coupon: { code: string; summary: string; ends_at: string | null } | null;
    /** The invoice a past-due plan is waiting for. */
    open_invoice: BillingInvoice | null;
};

export type BillingPaymentMethod = {
    gateway: string;
    type: string | null;
    brand: string | null;
    last_four: string | null;
    expires: string | null;
};

export type BillingDetails = {
    legal_name: string | null;
    email: string | null;
    address_line1: string | null;
    address_line2: string | null;
    city: string | null;
    state: string | null;
    postcode: string | null;
    country: string | null;
    tax_id: string | null;
};

export type BillingQuote = {
    currency: string;
    lines: { description: string; amount_minor: number }[];
    subtotal_minor: number;
    discount_minor: number;
    tax_minor: number;
    total_minor: number;
    /** Percent, e.g. "8". */
    tax_rate: string;
    tax_inclusive: boolean;
    coupon: { code: string; summary: string } | null;
};

/** What choosing a price would do, from `POST billing/preview`. */
export type BillingPreview = {
    mode: 'checkout' | 'upgrade' | 'downgrade';
    price_id: string;
    plan: string;
    from_plan?: string;
    interval: BillingInterval;
    currency: string;
    amount_minor: number;
    quote: BillingQuote | null;
    effective_at: string | null;
    gateway: 'stripe' | 'chip' | null;
    gateways: BillingGateway[];
    trial_days: number | null;
    /** True when confirming sends the owner to the gateway's page. */
    redirects: boolean;
    /** True when the gateway does the final sums and this is our estimate. */
    estimate: boolean;
    coupon_error: string | null;
};

export type BillingCheckout = {
    id: string;
    status: 'pending' | 'completed' | 'failed' | 'canceled' | 'expired';
    kind: 'subscribe' | 'change' | 'invoice' | 'payment_method';
};

/**
 * What the workspace has more of than its plan includes, and what was done
 * about it (after a plan ended or was downgraded). All zero when the
 * workspace is within its plan. `allowed: null` means unlimited.
 */
export type BillingOverPlan = {
    /** Channels paused because the plan has no room for them. */
    channels: { allowed: number | null; paused: number };
    /** Flows that were switched off for the plan and are still off. */
    flows: { allowed: number | null; switched_off: number };
    /** Members beyond the plan: they keep access, nobody new can join. */
    members: { allowed: number | null; used: number; over: number };
    /** Scheduled posts (one per channel) waiting for the plan to have room. */
    posts: { allowed: number | null; held: number };
};

export type BillingPageProps = {
    workspace: { name: string; slug: string };
    /** Owners manage billing; admins may only look. */
    canManage: boolean;
    subscription: BillingSubscription;
    usage: EntitlementsSummary;
    overPlan: BillingOverPlan;
    plans: BillingPlan[];
    currencies: string[];
    currency: string;
    gateways: Record<string, BillingGateway[]>;
    paymentMethod: BillingPaymentMethod | null;
    details: BillingDetails;
    invoices: BillingInvoice[];
    tax: { label: string; rate: string };
    checkout: BillingCheckout | null;
};
