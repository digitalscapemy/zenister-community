<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One post a channel has on its platform, made through Zenister or not,
 * with its newest numbers. Written by App\Actions\Insights\SyncChannelPosts,
 * read by App\Insights\PostHistory.
 *
 * @property string $id
 * @property int $team_id
 * @property string $channel_id
 * @property string $platform
 * @property string $external_id
 * @property string|null $post_target_id
 * @property string $kind post | quote | repost | reply
 * @property string|null $media_type
 * @property string|null $text
 * @property string|null $permalink
 * @property CarbonImmutable $published_at
 * @property int|null $impressions
 * @property int|null $reach
 * @property int|null $engagement
 * @property int|null $clicks
 * @property int|null $video_views
 * @property int|null $likes
 * @property int|null $comments
 * @property int|null $shares
 * @property array<string, int>|null $breakdown
 * @property CarbonImmutable|null $metrics_synced_at
 */
class ChannelPost extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    public const KINDS = ['post', 'quote', 'repost', 'reply'];

    /** The kinds that are the channel's own words: what an analysis reads by default. */
    public const OWN = ['post', 'quote', 'reply'];

    protected $guarded = [];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'metrics_synced_at' => 'immutable_datetime',
            'breakdown' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
