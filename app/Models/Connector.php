<?php

namespace App\Models;

use App\Enums\ConnectorReviewStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Admin switches for one platform. What the platform is and needs lives in
 * code (App\Connectors\ConnectorCatalog); this row only holds what an admin
 * can change.
 *
 * @property string $platform
 * @property bool $enabled
 * @property bool $publish_enabled
 * @property bool $inbox_enabled
 * @property bool $insights_enabled
 * @property array<string, mixed>|null $overrides
 * @property string|null $api_version
 * @property ConnectorReviewStatus $review_status
 * @property string|null $review_notes
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ConnectorApp> $apps
 */
#[Fillable([
    'platform',
    'enabled',
    'publish_enabled',
    'inbox_enabled',
    'insights_enabled',
    'overrides',
    'api_version',
    'review_status',
    'review_notes',
    'updated_by',
])]
class Connector extends Model
{
    protected $primaryKey = 'platform';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'enabled' => false,
        'publish_enabled' => true,
        'inbox_enabled' => true,
        'insights_enabled' => true,
        'review_status' => ConnectorReviewStatus::NotSubmitted->value,
    ];

    /**
     * Get the developer apps registered for this platform.
     *
     * @return HasMany<ConnectorApp, $this>
     */
    public function apps(): HasMany
    {
        return $this->hasMany(ConnectorApp::class, 'platform', 'platform');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'publish_enabled' => 'boolean',
            'inbox_enabled' => 'boolean',
            'insights_enabled' => 'boolean',
            'overrides' => 'array',
            'review_status' => ConnectorReviewStatus::class,
        ];
    }
}
