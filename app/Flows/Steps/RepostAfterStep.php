<?php

namespace App\Flows\Steps;

use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Enums\PostStatus;
use App\Exceptions\EntitlementException;
use App\Exceptions\Posts\PostException;
use App\Flows\TriggerContext;
use App\Flows\TriggerContexts;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Post it again later": some hours after a post went out, a copy of it is
 * published on the same channel. The copy is a post of its own, made
 * through SavePost and SchedulePost, so it is checked and counted like any
 * other. It carries the flow in its history, so the copy going out does
 * not set the same flow off again.
 */
class RepostAfterStep implements Step
{
    use FindsTarget;

    public function __construct(
        private SavePost $save,
        private SchedulePost $schedule,
    ) {}

    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        return $this->publishedAt($context)->addHours((int) ($config['hours'] ?? 0));
    }

    public function run(StepInput $input): array
    {
        $actor = $input->actor();
        $target = $this->target($input);

        if ($target->channel->disconnected_at !== null) {
            throw new StepFailed('no_channels', "{$target->channel->name} is not connected any more.");
        }

        $id = $input->progress['post_id'] ?? null;
        $copy = is_string($id) ? Post::query()->where('team_id', $input->team->id)->find($id) : null;

        try {
            $copy ??= DB::transaction(function () use ($input, $actor, $target) {
                $copy = $this->save->handle($actor, $input->team, $this->contentOf($target));

                $copy->forceFill([
                    'origin' => 'flow',
                    'metadata' => [TriggerContexts::POST_METADATA => [
                        'id' => $input->flow->id,
                        'run_id' => $input->run->id,
                        'repost_of' => $target->post_id,
                        'chain' => [...$input->context->chain, $input->flow->id],
                    ]],
                ])->save();

                $input->remember(['post_id' => $copy->id]);

                return $copy;
            });
        } catch (ValidationException|AuthorizationException $e) {
            throw new StepFailed('not_saved', $e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage());
        }

        $output = ['post_id' => $copy->id, 'repost_of' => $target->post_id];

        if ($copy->status !== PostStatus::Draft) {
            return $output;
        }

        try {
            $this->schedule->handle($actor, $copy);
        } catch (PostException|EntitlementException|ValidationException|AuthorizationException $e) {
            throw new StepFailed(
                $e instanceof EntitlementException ? 'plan_limit' : 'not_scheduled',
                rtrim($e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage(), '.').'. The copy was kept as a draft.',
                $output,
            );
        }

        return $output;
    }

    /**
     * What the post said on this channel, as input for SavePost.
     *
     * @return array<string, mixed>
     */
    private function contentOf(PostTarget $target): array
    {
        $post = $target->post;
        $media = $post->media()->get();
        $rows = fn (Collection $items) => $items->map(fn (PostMedia $item) => ['media_id' => $item->media_id, 'alt_text' => $item->alt_text])->values()->all();

        $own = $target->has_media_override
            ? $media->where('post_target_id', $target->id)
            : $media->whereNull('post_target_id')->where('part', 0);

        $chain = [];

        foreach ($post->chain() as $index => $part) {
            $chain[] = [
                'text' => $part['text'],
                'media' => $rows($media->whereNull('post_target_id')->where('part', $index + 1)),
            ];
        }

        return [
            'text' => (string) ($target->body_override ?? $post->body),
            'media' => $rows($own),
            'chain' => $chain,
            'targets' => [[
                'channel_id' => $target->channel_id,
                'options' => $target->options ?? [],
                'post_type' => $target->post_type,
            ]],
        ];
    }
}
