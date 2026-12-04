<?php

namespace App\Actions\Posts;

use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use App\Posts\PostAccess;
use Illuminate\Support\Facades\DB;

/**
 * A copy of a post as a new draft of your own: text, media, thread parts,
 * channels and their options. Times, results and after-publish actions are
 * not copied. Channels that are no longer connected are left out.
 */
class DuplicatePost
{
    public function handle(User $actor, Post $post): Post
    {
        $access = PostAccess::for($actor, $post->team);
        $access->authorize($access->canDuplicate($post));

        return DB::transaction(function () use ($actor, $post) {
            $options = $post->options ?? [];
            unset($options['after_publish']);

            $copy = new Post([
                'team_id' => $post->team_id,
                'author_id' => $actor->id,
                'body' => $post->body,
                'options' => $options === [] ? null : $options,
            ]);
            $copy->save();

            $targetIds = [];

            foreach ($post->targets()->with('channel')->get() as $target) {
                if ($target->channel->disconnected_at !== null) {
                    continue;
                }

                $new = new PostTarget([
                    'team_id' => $post->team_id,
                    'post_id' => $copy->id,
                    'channel_id' => $target->channel_id,
                    'platform' => $target->platform,
                    'post_type' => $target->post_type,
                    'body_override' => $target->body_override,
                    'has_media_override' => $target->has_media_override,
                    'options' => $target->options,
                ]);
                $new->save();

                $targetIds[$target->id] = $new->id;
            }

            foreach ($post->media()->get() as $media) {
                if ($media->post_target_id !== null && ! isset($targetIds[$media->post_target_id])) {
                    continue;
                }

                PostMedia::query()->create([
                    'team_id' => $post->team_id,
                    'post_id' => $copy->id,
                    'post_target_id' => $media->post_target_id === null ? null : $targetIds[$media->post_target_id],
                    'media_id' => $media->media_id,
                    'part' => $media->part,
                    'position' => $media->position,
                    'alt_text' => $media->alt_text,
                ]);
            }

            return $copy->refresh();
        });
    }
}
