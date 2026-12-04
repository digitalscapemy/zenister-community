<?php

namespace App\Models;

use App\Enums\EmailSuppressionReason;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An address we must not send mail to (hard bounce, spam complaint, or added by an admin).
 *
 * @property string $id
 * @property string $email
 * @property EmailSuppressionReason $reason
 * @property string $source
 * @property array<string, mixed>|null $detail
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $expires_at
 */
class EmailSuppression extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const SOURCE_SENDSCAPE = 'sendscape';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = ['email', 'reason', 'source', 'detail', 'expires_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => EmailSuppressionReason::class,
            'detail' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Addresses are stored lowercased, which keeps the unique index case-insensitive on every database.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => self::normalize($value));
    }

    /**
     * @param  Builder<EmailSuppression>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /**
     * Add an address to the list. An address that is already listed (and not expired) is left as it is.
     *
     * @param  array<string, mixed>|null  $detail
     */
    public static function suppress(
        string $email,
        EmailSuppressionReason $reason,
        string $source = self::SOURCE_SENDSCAPE,
        ?array $detail = null,
    ): self {
        $email = self::normalize($email);

        $existing = self::query()->where('email', $email)->first();

        if ($existing === null) {
            return self::query()->create(compact('email', 'reason', 'source', 'detail'));
        }

        if ($existing->expires_at !== null && $existing->expires_at->isPast()) {
            $existing->forceFill([
                'reason' => $reason,
                'source' => $source,
                'detail' => $detail,
                'expires_at' => null,
                'created_at' => now(),
            ])->save();
        }

        return $existing;
    }

    /**
     * Active suppression reasons for the given addresses, keyed by lowercased address.
     *
     * @param  array<int, string>  $emails
     * @return array<string, EmailSuppressionReason>
     */
    public static function reasonsFor(array $emails): array
    {
        $emails = array_values(array_unique(array_map(self::normalize(...), $emails)));

        if ($emails === []) {
            return [];
        }

        $reasons = [];

        foreach (self::query()->active()->whereIn('email', $emails)->get() as $suppression) {
            $reasons[$suppression->email] = $suppression->reason;
        }

        return $reasons;
    }
}
