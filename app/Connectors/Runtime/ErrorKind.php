<?php

namespace App\Connectors\Runtime;

/**
 * Why a platform call failed, in the terms the engine decides on.
 */
enum ErrorKind: string
{
    /** The channel's own credentials are dead: the user must reconnect. */
    case Auth = 'auth';

    /** Too many requests: wait `retryAfter` seconds, then try again. */
    case RateLimited = 'rate_limited';

    /** Temporary (5xx, timeout, network): try again later. Never expires a channel. */
    case Transient = 'transient';

    /** The platform refused the request and repeating it will not help. */
    case Permanent = 'permanent';

    /** Zenister's own developer app or bot is misconfigured. Not the channel's fault. */
    case AppCredentials = 'app_credentials';

    /** What the person typed is wrong (bad handle, wrong password, unsafe URL). */
    case InvalidInput = 'invalid_input';

    /** The connector does not do this yet. */
    case Unsupported = 'unsupported';

    /** A connect flow is waiting for the person (the one-time code was not seen yet). */
    case Pending = 'pending';

    public function isRetryable(): bool
    {
        return $this === self::RateLimited || $this === self::Transient;
    }
}
