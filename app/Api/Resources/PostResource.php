<?php

namespace App\Api\Resources;

use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\PublicId;
use App\Models\ApiKey;
use App\Models\Post;
use App\Models\PostTarget;
use App\Posts\PostPresenter;
use Illuminate\Support\Collection;

/**
 * The Post and PostTarget objects of the public API (docs/API.md section
 * 3). Built from App\Posts\PostPresenter, the shape the composer and Plan
 * use, so a post reads the same on every surface; this class only renames
 * IDs, writes times with a `Z` and leaves out what only the app's screens
 * need.
 *
 * Where the app and docs/API.md differ, the app wins:
 *   - a thread is `chain` on the post (not an option of each target);
 *   - a target has a `post_type` (the connector's kind of post);
 *   - a target that waits for its channel stays `scheduled` and says why
 *     in `hold`.
 *
 * `series_id` and `batch_id` name the series or batch a post came from;
 * their own endpoints are not part of the API yet.
 */
class PostResource
{
    public function __construct(private PostPresenter $presenter) {}

    /**
     * @return array<string, mixed>
     */
    public function one(Post $post, ApiContext $context): array
    {
        return $this->many([$post], $context)[0];
    }

    /**
     * @param  iterable<Post>  $posts
     * @return list<array<string, mixed>>
     */
    public function many(iterable $posts, ApiContext $context): array
    {
        $posts = Collection::make($posts)->values();
        $rows = $this->presenter->many($posts, $context->posts());

        $keys = ApiKey::query()
            ->where('team_id', $context->team->id)
            ->whereIn('id', $posts->pluck('api_key_id')->filter()->unique()->values()->all())
            ->get(['id', 'name'])
            ->keyBy('id');

        $data = [];

        foreach ($posts as $index => $post) {
            $data[] = $this->post($post, $rows[$index], $keys->get((string) $post->api_key_id));
        }

        return $data;
    }

    /**
     * Targets as a flat list (docs/API.md E26), in the order given.
     *
     * @param  iterable<PostTarget>  $targets
     * @return list<array<string, mixed>>
     */
    public function targets(iterable $targets, ApiContext $context): array
    {
        $targets = Collection::make($targets)->values();

        $posts = Post::query()
            ->where('team_id', $context->team->id)
            ->whereIn('id', $targets->pluck('post_id')->unique()->values()->all())
            ->get();

        $rows = $this->presenter->many($posts, $context->posts());
        $byId = [];

        foreach ($posts->values() as $index => $post) {
            foreach ($post->targets->values() as $position => $target) {
                $byId[$target->id] = self::target($rows[$index]['targets'][$position], $target);
            }
        }

        $data = [];

        foreach ($targets as $target) {
            if (isset($byId[$target->id])) {
                $data[] = $byId[$target->id];
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $row  The post as PostPresenter wrote it.
     * @return array<string, mixed>
     */
    private function post(Post $post, array $row, ?ApiKey $key): array
    {
        $targets = [];
        $updatedAt = $post->updated_at;

        foreach ($post->targets->values() as $position => $target) {
            $targets[] = self::target($row['targets'][$position], $target);

            // A post is as new as its newest target (docs/API.md section 3.1).
            if ($target->updated_at !== null && ($updatedAt === null || $target->updated_at->greaterThan($updatedAt))) {
                $updatedAt = $target->updated_at;
            }
        }

        return [
            'id' => PublicId::encode(PublicId::POST, $post->id),
            'status' => $row['status'],
            'text' => $row['text'],
            'media' => self::media($row['media']),
            'chain' => array_map(fn (array $part) => ['text' => $part['text'], 'media' => self::media($part['media'])], $row['chain']),
            'schedule' => [
                'mode' => $post->schedule_mode,
                'at' => $post->schedule_mode === 'at' ? ApiTime::format($post->scheduled_at) : null,
            ],
            'scheduled_at' => ApiTime::format($post->scheduled_at),
            'published_at' => ApiTime::format($post->published_at),
            'targets' => $targets,
            'series_id' => self::reference(PublicId::SERIES, $post->getAttribute('series_id')),
            'batch_id' => self::reference(PublicId::BATCH, $post->getAttribute('batch_import_id')),
            // The app calls its own posts "web"; the API calls them "app".
            'source' => $post->origin === 'web' ? 'app' : $post->origin,
            'created_by' => match (true) {
                $key !== null => ['type' => 'api_key', 'id' => PublicId::encode(PublicId::API_KEY, $key->id), 'name' => $key->name],
                $post->author !== null => ['type' => 'member', 'id' => PublicId::encode(PublicId::MEMBER, $post->author->id), 'name' => $post->author->name],
                default => null,
            },
            'metadata' => (object) ($post->metadata ?? []),
            'livemode' => $post->livemode,
            'created_at' => ApiTime::format($post->created_at),
            'updated_at' => ApiTime::format($updatedAt),
        ];
    }

    /**
     * @param  array<string, mixed>  $row  The target as PostPresenter wrote it.
     * @return array<string, mixed>
     */
    private static function target(array $row, PostTarget $target): array
    {
        return [
            'id' => PublicId::encode(PublicId::POST_TARGET, $target->id),
            'post_id' => PublicId::encode(PublicId::POST, $target->post_id),
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $target->channel_id),
            'platform' => $row['platform'],
            'post_type' => $row['post_type'],
            'status' => $row['status'],
            'text' => $row['text'],
            'media' => $row['media'] === null ? null : self::media($row['media']),
            'scheduled_at' => ApiTime::fromIso($row['scheduled_at']),
            'published_at' => ApiTime::fromIso($row['published_at']),
            'options' => $row['options'],
            'platform_post_id' => $row['platform_post_id'],
            'permalink' => $row['permalink'],
            'attempts' => $row['attempts'],
            'next_attempt_at' => ApiTime::fromIso($row['next_attempt_at']),
            'hold' => $row['hold'] === null ? null : [
                'reason' => $row['hold']['reason'],
                'message' => $row['hold']['message'],
                'since' => ApiTime::fromIso($row['hold']['since']),
                'until' => ApiTime::fromIso($row['hold']['until']),
            ],
            'error' => $row['error'] === null ? null : [
                'class' => $row['error']['class'],
                'code' => $row['error']['code'],
                'message' => $row['error']['message'],
                'platform_code' => $row['error']['platform_code'],
                'platform_message' => $row['error']['platform_message'],
                'action_url' => null,
                'occurred_at' => ApiTime::fromIso($row['error']['occurred_at']),
            ],
            'created_at' => ApiTime::format($target->created_at),
            'updated_at' => ApiTime::format($target->updated_at),
        ];
    }

    private static function reference(string $prefix, mixed $id): ?string
    {
        return is_string($id) && $id !== '' ? PublicId::encode($prefix, $id) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $media
     * @return list<array{media_id: string|null, alt_text: string|null}>
     */
    private static function media(array $media): array
    {
        return array_map(fn (array $item) => [
            'media_id' => PublicId::encode(PublicId::MEDIA, (string) $item['media_id']),
            'alt_text' => $item['alt_text'],
        ], $media);
    }
}
