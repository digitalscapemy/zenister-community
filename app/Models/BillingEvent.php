<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An event a payment gateway sent. Stored before anything is done with it;
 * `(gateway, event_id)` is unique, so a repeat is recognised and skipped.
 *
 * @property string $id
 * @property string $gateway
 * @property string $event_id
 * @property string $type
 * @property string $kind
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 * @property array<string, mixed> $payload
 * @property Carbon|null $occurred_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['gateway', 'event_id', 'type', 'kind', 'status', 'attempts', 'error', 'payload', 'occurred_at', 'processed_at'])]
class BillingEvent extends Model
{
    use HasUuids;

    public const RECEIVED = 'received';

    public const PROCESSED = 'processed';

    public const IGNORED = 'ignored';

    public const FAILED = 'failed';

    /**
     * Whether nothing is left to do with this event.
     */
    public function isDone(): bool
    {
        return in_array($this->status, [self::PROCESSED, self::IGNORED], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'payload' => 'array',
            'occurred_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
