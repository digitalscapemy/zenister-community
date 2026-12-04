<?php

namespace App\Models;

use App\Onboarding\OnboardingStep;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One person's place in the guided start, and whether they were welcomed
 * by email. Read and changed through App\Onboarding\Onboarding.
 *
 * @property int $id
 * @property int $user_id
 * @property OnboardingStep $step
 * @property Carbon|null $finished_at
 * @property Carbon|null $welcomed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'step', 'finished_at', 'welcomed_at'])]
class UserOnboarding extends Model
{
    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'step' => OnboardingStep::Channel->value,
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step' => OnboardingStep::class,
            'finished_at' => 'datetime',
            'welcomed_at' => 'datetime',
        ];
    }
}
