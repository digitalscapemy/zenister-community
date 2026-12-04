<?php

namespace App\Flows\Steps;

use App\Actions\Media\ImportMediaFromUrl;
use App\Actions\Posts\QueuePost;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Enums\MediaStatus;
use App\Enums\PostStatus;
use App\Exceptions\EntitlementException;
use App\Exceptions\Posts\PostException;
use App\Flows\TriggerContext;
use App\Flows\TriggerContexts;
use App\Models\Channel;
use App\Models\Post;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * "Create a post" from a template: as a draft, into the queue, or
 * scheduled some minutes later. It goes through SavePost and QueuePost or
 * SchedulePost like a post a member writes, so validation, permissions and
 * the monthly post allowance are the same. The post gets `origin = flow`
 * and remembers which flows led to it (loop protection).
 *
 * When the post cannot be queued or scheduled (it does not fit a channel,
 * the plan is used up, there are no queue slots), it stays a draft for a
 * person to look at and the action fails with the reason.
 */
class CreatePostStep implements Step
{
    public function __construct(
        private SavePost $save,
        private QueuePost $queue,
        private SchedulePost $schedule,
        private ImportMediaFromUrl $import,
    ) {}

    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        return null;
    }

    public function run(StepInput $input): array
    {
        $actor = $input->actor();
        $post = $this->existing($input) ?? $this->draft($input, $actor);
        $output = ['post_id' => $post->id, 'mode' => (string) ($input->config['mode'] ?? 'draft'), ...array_diff_key($input->progress, ['post_id' => true])];

        // Nothing more to do for a draft, or when an earlier try already gave the post its time.
        if ($output['mode'] === 'draft' || $post->status !== PostStatus::Draft) {
            return $output;
        }

        try {
            if ($output['mode'] === 'queue') {
                $post = $this->queue->handle($actor, $post);
            } else {
                $at = CarbonImmutable::now()->addMinutes(max(1, (int) ($input->config['offset_minutes'] ?? 1)));
                $post = $this->schedule->handle($actor, $post, $at->utc()->format('Y-m-d\TH:i:s\Z'));
            }
        } catch (PostException|EntitlementException|ValidationException|AuthorizationException $e) {
            throw new StepFailed(
                $e instanceof EntitlementException ? 'plan_limit' : 'not_scheduled',
                self::sentence($e).' The post was kept as a draft.',
                $output,
            );
        }

        return [...$output, 'scheduled_at' => $post->scheduled_at?->toIso8601String()];
    }

    /**
     * The post an interrupted try of this action already wrote.
     */
    private function existing(StepInput $input): ?Post
    {
        $id = $input->progress['post_id'] ?? null;

        return is_string($id) ? Post::query()->where('team_id', $input->team->id)->find($id) : null;
    }

    private function draft(StepInput $input, User $actor): Post
    {
        $text = $input->render('text_template');

        if ($text === '') {
            throw new StepFailed('empty_post', 'The template left nothing to post: every variable in it was empty.');
        }

        $channels = Channel::query()
            ->where('team_id', $input->team->id)
            ->connected()
            ->whereIn('id', (array) ($input->config['channel_ids'] ?? []))
            ->pluck('id')
            ->all();

        if ($channels === []) {
            throw new StepFailed('no_channels', 'None of the channels of this action are connected any more.');
        }

        [$media, $note] = $this->image($input, $actor);

        try {
            // The post and the note of its ID are written together: a crash leaves both or neither.
            return DB::transaction(function () use ($input, $actor, $text, $channels, $media, $note) {
                $post = $this->save->handle($actor, $input->team, [
                    'text' => $text,
                    'media' => $media,
                    'targets' => array_map(fn (string $id) => ['channel_id' => $id], $channels),
                ]);

                $post->forceFill([
                    'origin' => 'flow',
                    'metadata' => [...($post->metadata ?? []), TriggerContexts::POST_METADATA => [
                        'id' => $input->flow->id,
                        'run_id' => $input->run->id,
                        'chain' => [...$input->context->chain, $input->flow->id],
                    ]],
                ])->save();

                $input->remember(['post_id' => $post->id, ...$note]);

                return $post;
            });
        } catch (ValidationException|AuthorizationException $e) {
            throw new StepFailed('not_saved', self::sentence($e));
        }
    }

    /**
     * The item's image as a file of the media library, when the action
     * asks for it. A picture that cannot be fetched never stops the post.
     *
     * @return array{0: list<array{media_id: string}>, 1: array<string, string>}
     */
    private function image(StepInput $input, User $actor): array
    {
        $url = $input->context->ref('image_url');

        if (empty($input->config['include_image']) || $url === null) {
            return [[], []];
        }

        try {
            $media = $this->import->handle($input->team, $actor, $url);

            if ($media->status === MediaStatus::Ready) {
                return [[['media_id' => $media->id]], []];
            }

            return [[], ['image' => 'The image was still being processed, so the post was made without it.']];
        } catch (Throwable $e) {
            return [[], ['image' => 'The image could not be added, so the post was made without it.']];
        }
    }

    private static function sentence(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return (string) collect($e->errors())->flatten()->first();
        }

        return rtrim($e->getMessage(), '.').'.';
    }
}
