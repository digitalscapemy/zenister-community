<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /**
     * Whether money was taken, in full or in part still held.
     */
    public function wasPaid(): bool
    {
        return in_array($this, [self::Succeeded, self::Refunded, self::PartiallyRefunded], true);
    }
}
