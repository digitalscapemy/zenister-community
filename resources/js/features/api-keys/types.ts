/** Mirrors what `App\Http\Controllers\Settings\ApiKeyController` sends. */

export type ApiKeyMode = 'live' | 'test';

export type ApiKey = {
    id: string;
    name: string;
    mode: ApiKeyMode;
    /** The start and the end of the key, e.g. `zen_live_a1b2…9xYz`. Never the key. */
    masked: string;
    /** Scope names, e.g. `posts:read`. */
    scopes: string[];
    created_by: string | null;
    created_at: string | null;
    last_used_at: string | null;
    expires_at: string | null;
    expired: boolean;
    revoked_at: string | null;
};

/** One thing a key may be allowed to do. */
export type ApiScopeOption = {
    value: string;
    label: string;
    description: string;
};

/** A key right after it was created: the only time the key itself is sent. */
export type NewApiKey = {
    id: string;
    name: string;
    token: string;
};
