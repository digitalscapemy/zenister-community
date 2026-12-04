<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One media file attached to a post, in order.
 *
 * `post_target_id` null = the post's own media; set = that channel's
 * override. `part` 0 = the post itself; n = the n-th follow-up part of a
 * thread. `media_id` points at the media library by ID, without a foreign key.
 *
 * @property string $id
 * @property int $team_id
 * @property string $post_id
 * @property string|null $post_target_id
 * @property string $media_id
 * @property int $part
 * @property int $position
 * @property string|null $alt_text
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Post $post
 */
#[Fillable(['team_id', 'post_id', 'post_target_id', 'media_id', 'part', 'position', 'alt_text'])]
class PostMedia extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'post_media';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'part' => 0,
        'position' => 0,
    ];

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'part' => 'integer',
            'position' => 'integer',
        ];
    }
}
