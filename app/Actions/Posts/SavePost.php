<?php

namespace App\Actions\Posts;

use App\Actions\Engine\ReturnTargetsToDraft;
use App\Actions\Engine\SettlePost;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Enums\PostTargetStatus;
use App\Exceptions\Posts\InvalidPostState;
use App\Exceptions\Posts\PostValidationFailed;
use App\Exceptions\Posts\StaleRevision;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Models\Team;
use App\Models\User;
use App\Posts\MediaLibrary;
use App\Posts\PostAccess;
use App\Posts\PostQuota;
use App\Posts\PostValidator;
use App\Posts\ScheduleTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create a draft, or save changes to a post (the composer's autosave).
 *
 * Input, all keys optional; a key that is absent leaves that part alone:
 *   text          string|null
 *   media         list<{media_id, alt_text?}>
 *   chain         list<{text, media?: list<{media_id, alt_text?}>}>   follow-up parts of a thread
 *   after_publish {first_comment?: {text}, repost_after_hours?, delete_after?: {at?, days?}}|null   carried out per channel once it is published (StartAfterPublish)
 *   targets       list<{channel_id, text?, media?, options?, post_type?, scheduled_at?}>
 *   timezone      IANA name used to read `targets.*.scheduled_at`
 *   revision      the revision the editor loaded; a mismatch is refused
 *
 * Rules:
 *   - A draft can always be saved, whatever is wrong with it.
 *   - Nothing can be saved while a target is being published.
 *   - Targets that went out are never changed or removed.
 *   - Saving a post with failed targets takes those back to draft ("fix in composer").
 *   - A post that stays scheduled must still fit its channels, or the save is refused.
 */
class SavePost
{
    public function __construct(
        private ConnectorRegistry $registry,
        private MediaLibrary $library,
        private PostValidator $validator,
        private PostQuota $quota,
        private ReturnTargetsToDraft $toDraft,
        private SettlePost $settle,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException|ValidationException|InvalidPostState|StaleRevision|PostValidationFailed
     */
    public function handle(User $actor, Team $team, array $data, ?Post $post = null): Post
    {
        $access = PostAccess::for($actor, $team);
        $access->authorize($post === null ? $access->canDraft() : $access->canUpdate($post));

        // The composer sends the whole draft on every save: what is stored may be sent back as it is.
        if (! empty($data['after_publish']) && ! $access->canPublish() && self::afterPublish($data['after_publish']) != ($post?->options['after_publish'] ?? null)) {
            throw new AuthorizationException('Only editors and admins can add after-publish actions.');
        }

        return DB::transaction(function () use ($actor, $team, $data, $post) {
            if ($post === null) {
                $post = new Post(['team_id' => $team->id, 'author_id' => $actor->id]);
                $post->save();
            } else {
                $post = Post::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($post->id);

                if (isset($data['revision']) && (int) $data['revision'] !== $post->revision) {
                    throw new StaleRevision($post->revision);
                }

                // An occurrence of a repeating post edited by hand no longer follows its series.
                PostSeries::touchedByHand($post);
            }

            $targets = $post->targets()->get();

            if ($targets->contains(fn (PostTarget $target) => $target->status->isInFlight())) {
                throw new InvalidPostState('This post is being published right now. Try again in a moment.');
            }

            $this->assertMediaInLibrary($team, $data);

            if (array_key_exists('text', $data)) {
                $post->body = $data['text'] === '' ? null : $data['text'];
            }

            $options = $post->options ?? [];

            if (array_key_exists('chain', $data)) {
                $options['chain'] = array_map(fn (array $part) => ['text' => (string) ($part['text'] ?? '')], array_values($data['chain'] ?? []));

                if ($options['chain'] === []) {
                    unset($options['chain']);
                }
            }

            if (array_key_exists('after_publish', $data)) {
                $options['after_publish'] = self::afterPublish($data['after_publish']);

                if ($options['after_publish'] === null) {
                    unset($options['after_publish']);
                }
            }

            $post->options = $options === [] ? null : $options;
            $post->revision++;
            $post->save();

            if (array_key_exists('media', $data)) {
                $this->replaceMedia($post, null, 0, $data['media'] ?? []);
            }

            if (array_key_exists('chain', $data)) {
                PostMedia::query()->where('post_id', $post->id)->whereNull('post_target_id')->where('part', '>', 0)->delete();

                foreach (array_values($data['chain'] ?? []) as $index => $part) {
                    $this->replaceMedia($post, null, $index + 1, $part['media'] ?? []);
                }
            }

            if (array_key_exists('targets', $data)) {
                $this->replaceTargets($post, $team, array_values($data['targets'] ?? []), ScheduleTime::zone($team, $data['timezone'] ?? null));
            }

            $post->unsetRelation('targets')->unsetRelation('media');

            // "Fix in composer": a failed target that was edited starts over as a draft.
            $this->toDraft->handle($team, $post->targets->filter(fn (PostTarget $target) => $target->status === PostTargetStatus::Failed));

            $post->unsetRelation('targets');

            $scheduled = $post->targets->filter(fn (PostTarget $target) => $target->status === PostTargetStatus::Scheduled);

            if ($scheduled->isNotEmpty()) {
                $report = $this->validator->validate($post, $scheduled);

                if (! $report->valid()) {
                    throw new PostValidationFailed($report);
                }
            }

            $this->settle->handle($post);

            return $post->refresh();
        });
    }

    /**
     * Replace the targets that have not gone out with the given list,
     * matched by channel.
     *
     * @param  list<array<string, mixed>>  $input
     */
    private function replaceTargets(Post $post, Team $team, array $input, string $timezone): void
    {
        $existing = $post->targets()->get()->keyBy('channel_id');
        $wanted = collect($input)->keyBy('channel_id');

        $channels = Channel::query()
            ->where('team_id', $team->id)
            ->whereIn('id', $wanted->keys()->all())
            ->get()
            ->keyBy('id');

        foreach ($existing as $channelId => $target) {
            if ($wanted->has($channelId) || $target->status->isPublished()) {
                continue;
            }

            $this->quota->release($team, $target);
            $target->delete();
        }

        foreach ($input as $index => $row) {
            $channel = $channels->get($row['channel_id']);
            $target = $existing->get($row['channel_id']);

            // Only a channel of this workspace that is still connected can be added.
            if ($channel === null || ($target === null && $channel->disconnected_at !== null)) {
                throw ValidationException::withMessages(["targets.{$index}.channel_id" => 'That channel is not connected to this workspace.']);
            }

            if ($target !== null && $target->status->isPublished()) {
                continue;
            }

            $target ??= new PostTarget([
                'team_id' => $team->id,
                'post_id' => $post->id,
                'channel_id' => $channel->id,
                'platform' => $channel->platform,
            ]);

            $target->body_override = ($row['text'] ?? null) === '' ? null : ($row['text'] ?? null);
            $target->options = empty($row['options']) ? null : $row['options'];
            $target->post_type = $row['post_type'] ?? $this->defaultPostType($channel->platform);
            $target->has_media_override = array_key_exists('media', $row) && $row['media'] !== null;

            // A channel's own time is part of the draft. Once scheduled, it moves with "reschedule".
            if ($target->status === PostTargetStatus::Draft) {
                $own = $row['scheduled_at'] ?? null;

                $target->has_time_override = is_string($own) && $own !== '';
                $target->scheduled_at = $target->has_time_override ? ScheduleTime::resolve($own, $timezone, "targets.{$index}.scheduled_at") : null;
            }

            $target->save();

            $this->replaceMedia($post, $target->id, 0, $target->has_media_override ? $row['media'] : []);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $media
     */
    private function replaceMedia(Post $post, ?string $targetId, int $part, array $media): void
    {
        PostMedia::query()
            ->where('post_id', $post->id)
            ->where('part', $part)
            ->when($targetId === null, fn ($query) => $query->whereNull('post_target_id'), fn ($query) => $query->where('post_target_id', $targetId))
            ->delete();

        foreach ($media as $position => $item) {
            PostMedia::query()->create([
                'team_id' => $post->team_id,
                'post_id' => $post->id,
                'post_target_id' => $targetId,
                'media_id' => $item['media_id'],
                'part' => $part,
                'position' => $position,
                'alt_text' => ($item['alt_text'] ?? null) === '' ? null : ($item['alt_text'] ?? null),
            ]);
        }
    }

    /**
     * Every media ID in the input must be a file of this workspace.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMediaInLibrary(Team $team, array $data): void
    {
        $fields = [];

        foreach ((array) ($data['media'] ?? []) as $index => $item) {
            $fields["media.{$index}.media_id"] = $item['media_id'] ?? null;
        }

        foreach (array_values((array) ($data['chain'] ?? [])) as $part => $row) {
            foreach ((array) ($row['media'] ?? []) as $index => $item) {
                $fields["chain.{$part}.media.{$index}.media_id"] = $item['media_id'] ?? null;
            }
        }

        foreach (array_values((array) ($data['targets'] ?? [])) as $target => $row) {
            foreach ((array) ($row['media'] ?? []) as $index => $item) {
                $fields["targets.{$target}.media.{$index}.media_id"] = $item['media_id'] ?? null;
            }
        }

        $ids = array_values(array_unique(array_filter($fields, 'is_string')));

        if ($ids === []) {
            return;
        }

        $found = $this->library->find($team, $ids);
        $missing = array_filter($fields, fn ($id) => ! is_string($id) || ! isset($found[$id]));

        if ($missing !== []) {
            throw ValidationException::withMessages(array_map(fn () => 'That file is not in this workspace\'s media library.', $missing));
        }
    }

    /**
     * The shape kept for "after publish" actions (the product spec section
     * 3.2). They are stored with the post; once a channel is published
     * App\Actions\Engine\StartAfterPublish turns each into a run of Flows.
     *
     * @return array<string, mixed>|null
     */
    private static function afterPublish(mixed $input): ?array
    {
        if (! is_array($input)) {
            return null;
        }

        $actions = [];

        if (is_string($input['first_comment']['text'] ?? null) && trim($input['first_comment']['text']) !== '') {
            $actions['first_comment'] = ['text' => $input['first_comment']['text']];
        }

        if (is_numeric($input['repost_after_hours'] ?? null)) {
            $actions['repost_after_hours'] = (int) $input['repost_after_hours'];
        }

        if (is_array($input['delete_after'] ?? null)) {
            $delete = array_filter([
                'at' => is_string($input['delete_after']['at'] ?? null) ? $input['delete_after']['at'] : null,
                'days' => is_numeric($input['delete_after']['days'] ?? null) ? (int) $input['delete_after']['days'] : null,
            ], fn ($value) => $value !== null);

            if ($delete !== []) {
                $actions['delete_after'] = $delete;
            }
        }

        return $actions === [] ? null : $actions;
    }

    private function defaultPostType(string $platform): string
    {
        if (! $this->registry->has($platform)) {
            return 'feed';
        }

        return $this->registry->get($platform)->manifest()->postTypes[0]->key ?? 'feed';
    }
}
