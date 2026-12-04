<?php

namespace App\Enums;

/**
 * The three error classes people and API clients see: who has to act.
 * See the product spec section 7.4 and docs/API.md section 3.5.
 */
enum PublishErrorClass: string
{
    /** A temporary problem. Zenister retries by itself; afterwards the person can press Retry. */
    case Retry = 'retry';
    /** The channel must be reconnected. */
    case ReconnectRequired = 'reconnect_required';
    /** The platform refused the content. Fix the post. */
    case UserError = 'user_error';
}
