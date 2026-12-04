/** Mirrors `App\Enums\ChannelStatus`. A disconnected channel is never listed. */
export type ChannelStatus = 'active' | 'reconnect_required' | 'paused';

/** A social account connected to the current workspace. */
export type Channel = {
    id: string;
    platform: string;
    kind: string;
    name: string;
    handle: string | null;
    avatarUrl: string | null;
    profileUrl: string | null;
    status: ChannelStatus;
    /**
     * Why it needs a reconnect: `token_revoked`, `token_expired`, `bot_removed`, ...
     * On a paused channel: `plan_limit` when Zenister paused it because the
     * workspace has more channels than its plan includes; `null` when a person did.
     */
    statusReason: string | null;
    lastHealthCheckAt: string | null;
    lastHealthError: string | null;
    connectedAt: string | null;
    /** Only set when the access runs out on that date and cannot renew itself. */
    expiresAt: string | null;
};

/** How a platform is connected. Mirrors `ConnectorDefinition::AUTH_*`. */
export type ConnectMethod =
    | 'oauth2'
    | 'oauth2_pkce'
    | 'credentials'
    | 'instance_oauth'
    | 'bot_code';

/** One thing the person types to connect. */
export type ConnectField = {
    name: string;
    label: string;
    type: 'text' | 'password' | 'url';
    required: boolean;
    placeholder: string | null;
    help: string | null;
};

/** `available`, switched off by an administrator, or outside the plan. */
export type PlatformAvailability = 'available' | 'unavailable' | 'not_in_plan';

/** One of the 14 platforms, as the Channels screen needs it. */
export type ConnectorPlatform = {
    platform: string;
    name: string;
    /** What becomes a channel: "Page", "Account (handle)", "Channel or group". */
    channel: string;
    auth: ConnectMethod;
    connect_fields: ConnectField[];
    connect_help: string | null;
    help_url: string | null;
    availability: PlatformAvailability;
    /** Whether posts can already be published to it. */
    can_publish: boolean;
};

/** A one-time code the person still has to post (Telegram). */
export type PendingCode = {
    platform: string;
    code: string;
    expiresAt: string;
    details: { bot_username?: string };
    channelId: string | null;
};

/** The outcome of coming back from a platform's sign-in. */
export type ChannelNotice = {
    type: 'success' | 'error';
    message: string;
    platform: string | null;
};

export type ChannelLimit = {
    used: number;
    /** `null` means unlimited. */
    allowed: number | null;
};

/** One account a sign-in returned, on the "Choose accounts to connect" screen. */
export type AccountCandidate = {
    /** The platform's own ID of the account. */
    id: string;
    name: string;
    handle: string | null;
    avatarUrl: string | null;
    /** `page`, `profile`, `business`, `blog`, `location`, ... */
    kind: string;
    /** Already a channel of this workspace: choosing it renews its access and uses no slot. */
    connected: boolean;
};

/** The accounts of one sign-in, waiting on the server for a choice. */
export type AccountSelection = {
    id: string;
    platform: string;
    platformName: string;
    expiresAt: string;
};

export type ChannelLimitLeft = ChannelLimit & {
    /** How many more channels fit. `null` means unlimited. */
    remaining: number | null;
};
