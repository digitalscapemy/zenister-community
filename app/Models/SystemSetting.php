<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One admin-managed setting. `value` is always encrypted; read and write
 * settings through App\Settings\SystemSettings, never through this model.
 *
 * @property string $key
 * @property string $group
 * @property string $value
 * @property bool $is_secret
 * @property string|null $hint
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['key', 'group', 'value', 'is_secret', 'hint', 'updated_by'])]
#[Hidden(['value'])]
class SystemSetting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_secret' => 'boolean',
        ];
    }
}
