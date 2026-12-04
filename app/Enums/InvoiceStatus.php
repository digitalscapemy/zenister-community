<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    /** Being put together; has no number yet. */
    case Draft = 'draft';
    /** Issued and waiting to be paid. */
    case Open = 'open';
    case Paid = 'paid';
    case Void = 'void';
    /** Issued, never paid, and given up on. */
    case Uncollectible = 'uncollectible';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Open => 'Open',
            self::Paid => 'Paid',
            self::Void => 'Void',
            self::Uncollectible => 'Unpaid',
            self::Refunded => 'Refunded',
        };
    }
}
