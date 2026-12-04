export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    /** Whether "Create workspace" shows: a workspace they own is on a paid plan. */
    canCreateWorkspaces: boolean;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};

export type SocialProviderKey = 'google' | 'github';

/** A sign-in provider that is switched on in /admin. */
export type SocialProvider = {
    key: SocialProviderKey;
    name: string;
};

/** Security settings: the Google/GitHub accounts section. */
export type ConnectedAccounts = {
    /** False when disconnecting would leave no way to log in. */
    canDisconnect: boolean;
    status: { type: 'success' | 'error'; message: string } | null;
    providers: (SocialProvider & {
        /** Whether new connections to this provider are possible. */
        available: boolean;
        connected: boolean;
        email: string | null;
    })[];
};
