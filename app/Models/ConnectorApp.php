<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A developer app registered with a platform (client ID, secret, ...).
 * `credentials` is encrypted; read it through App\Connectors\ConnectorApps.
 *
 * @property string $id
 * @property string $platform
 * @property string $label
 * @property string $environment
 * @property bool $is_active
 * @property string|null $instance_host
 * @property array<string, mixed>|null $credentials
 * @property array<string, string>|null $credentials_hint
 * @property string $health
 * @property Carbon|null $last_test_at
 * @property string|null $last_test_error
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Connector $connector
 */
#[Fillable([
    'platform',
    'label',
    'environment',
    'is_active',
    'instance_host',
    'credentials',
    'credentials_hint',
    'health',
    'last_test_at',
    'last_test_error',
    'created_by',
])]
#[Hidden(['credentials'])]
class ConnectorApp extends Model
{
    use HasUuids, SoftDeletes;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'environment' => 'production',
        'is_active' => false,
        'health' => 'unknown',
    ];

    /**
     * Get the platform this app belongs to.
     *
     * @return BelongsTo<Connector, $this>
     */
    public function connector(): BelongsTo
    {
        return $this->belongsTo(Connector::class, 'platform', 'platform');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'credentials' => 'encrypted:array',
            'credentials_hint' => 'array',
            'last_test_at' => 'datetime',
        ];
    }
}
