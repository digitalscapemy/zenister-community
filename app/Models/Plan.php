<?php

namespace App\Models;

use App\Entitlements\Entitlements;
use App\Enums\PlanStatus;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property int $tier
 * @property PlanStatus $status
 * @property bool $is_public
 * @property bool $is_default
 * @property int $trial_days
 * @property array<string, mixed> $entitlements
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, PlanPrice> $prices
 * @property-read Collection<int, Subscription> $subscriptions
 */
#[Fillable(['key', 'name', 'description', 'tier', 'status', 'is_public', 'is_default', 'trial_days', 'entitlements', 'sort'])]
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use HasFactory, HasUuids;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        $flush = fn () => app(Entitlements::class)->flush();

        static::saved($flush);
        static::deleted($flush);
    }

    /**
     * Get the plan new teams are put on.
     */
    public static function default(): ?self
    {
        return static::query()->where('is_default', true)->first();
    }

    /**
     * Get the prices for this plan.
     *
     * @return HasMany<PlanPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class);
    }

    /**
     * Get the subscriptions on this plan.
     *
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tier' => 'integer',
            'status' => PlanStatus::class,
            'is_public' => 'boolean',
            'is_default' => 'boolean',
            'trial_days' => 'integer',
            'entitlements' => 'array',
            'sort' => 'integer',
        ];
    }
}
