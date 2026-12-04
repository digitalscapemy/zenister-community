<?php

namespace App\Billing\Exceptions;

use RuntimeException;

/**
 * A billing request that cannot be done, with a sentence fit to show the
 * person who asked: an invalid coupon, a declined card, a plan that is not
 * for sale. Expected, so it is not reported.
 */
class BillingException extends RuntimeException
{
    /**
     * @param  string|null  $field  The form field the message belongs to, if any.
     */
    public function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    public function report(): void
    {
        //
    }
}
