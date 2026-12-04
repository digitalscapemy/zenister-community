<?php

namespace App\Api\Posts;

use App\Actions\Posts\QueuePost;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost;
use App\Actions\Posts\UnschedulePost;
use App\Actions\Series\StartSeries;
use App\Api\ApiContext;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Enums\PostStatus;
use App\Enums\TeamPermission;
use App\Exceptions\Posts\NoQueueSlots;
use App\Exceptions\Posts\PostValidationFailed;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Posts\PostValidator;
use App\Posts\SlotAllocator;
use App\Posts\ValidationReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Creates and changes posts for the API by running the same actions as the
 * composer (App\Actions\Posts): a post is saved as a draft first, then
 * scheduled or published, so the same validation, plan limits and
 * permissions apply on every surface.
 *
 * What the API adds: one request does both steps, and a post that cannot
 * be scheduled is not left behind as a draft.
 *
 * Mode "queue" gives every channel of the post the next free slot of its
 * own queue (App\Actions\Posts\QueuePost). A test key never takes a slot
 * away from the real queue: its post is scheduled at the time of the next
 * free slot without holding it.
 */
class PostWriter
{
    public function __construct(
        private SavePost $save,
        private SchedulePost $schedule,
        private UnschedulePost $unschedule,
        private PostValidator $validator,
        private QueuePost $queue,
        private StartSeries $series,
        private SlotAllocator $slots,
    ) {}

    /**
     * `POST /posts`.
     *
     * @throws Throwable
     */
    public function create(ApiContext $context, PostInput $input): Post
    {
        $this->authorizeMode($context, $input);

        if ($input->repeat !== null) {
            // The posts a series writes later are real ones: there is no test copy of a series.
            $context->requireLive('make a post repeat');
        }

        $post = $this->draft($context, $input);

        if ($input->mode === 'draft') {
            return $post;
        }

        try {
            if ($input->repeat !== null && $input->at !== null) {
                // The post becomes the first occurrence of a new series, scheduled by the series' rule.
                $this->series->handle($context->actor, $post, $input->at->toIso8601String(), null, $input->repeat);

                return $post->refresh();
            }

            if ($input->mode === 'queue') {
                return $this->enqueue($context, $post);
            }

            // Null = now. Scheduling is one transaction: when it is refused nothing was reserved.
            return $this->schedule->handle($context->actor, $post, $input->at?->toIso8601String());
        } catch (Throwable $e) {
            // Still a draft = scheduling was refused and rolled back. Anything else was scheduled and stays.
            if ($post->refresh()->status === PostStatus::Draft) {
                $this->discard($post);
            }

            throw $this->withRequestOrder($e, $input);
        }
    }

    /**
     * `POST /posts/validate`: what `create()` would say, without keeping
     * anything. The draft is written inside a transaction that is always
     * rolled back.
     *
     * @return array{report: ValidationReport, targets: list<array{channel_id: string, scheduled_at: string|null}>, no_queue_slots: list<string>} `no_queue_slots`: channels a "queue" post could not be placed on.
     *
     * @throws Throwable
     */
    public function dryRun(ApiContext $context, PostInput $input): array
    {
        DB::beginTransaction();

        try {
            $post = $this->save->handle($context->actor, $context->team, $input->content);
            $post->unsetRelations();

            $targets = [];
            $missing = [];

            foreach ($post->targets as $target) {
                $slot = $input->mode === 'queue' ? $this->nextSlot($context, $target) : null;

                if ($input->mode === 'queue' && $slot === null) {
                    $missing[] = $target->channel_id;
                }

                $targets[] = [
                    'channel_id' => $target->channel_id,
                    'scheduled_at' => match ($input->mode) {
                        'at' => ($target->has_time_override ? $target->scheduled_at : $input->at)?->toIso8601String(),
                        'now' => now()->toIso8601String(),
                        'queue' => $slot?->toIso8601String(),
                        default => null,
                    },
                ];
            }

            return ['report' => $this->validator->validate($post), 'targets' => $targets, 'no_queue_slots' => $missing];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * `PATCH /posts/{id}`: content first, then the schedule when it was sent.
     *
     * @throws Throwable
     */
    public function update(ApiContext $context, Post $post, PostInput $input): Post
    {
        if (in_array($post->status, [PostStatus::Publishing, PostStatus::Published], true)) {
            throw Problem::invalidState(
                $post->status === PostStatus::Publishing ? 'This post is being published right now.' : 'A published post cannot be changed.',
                $post->status->value,
                ['draft', 'scheduled', 'partial', 'failed'],
            );
        }

        if ($input->mode !== null) {
            $this->authorizeMode($context, $input);
        }

        $change = function () use ($context, $post, $input): Post {
            if ($input->content !== []) {
                $post = $this->save->handle($context->actor, $context->team, $input->content, $post);
            }

            if ($input->hasMetadata) {
                $post->forceFill(['metadata' => $input->metadata])->save();
            }

            return match ($input->mode) {
                'at' => $this->schedule->handle($context->actor, $post, $input->at?->toIso8601String()),
                'queue' => $this->enqueue($context, $post),
                'draft' => $post->status === PostStatus::Draft ? $post : $this->unschedule->handle($context->actor, $post),
                default => $post,
            };
        };

        try {
            if ($input->mode !== 'now') {
                return DB::transaction($change);
            }

            // "Now" hands the post to the queue, which must see it committed.
            return $this->schedule->handle($context->actor, $change());
        } catch (Throwable $e) {
            throw $this->withRequestOrder($e, $input);
        }
    }

    /**
     * Who may only write drafts cannot schedule.
     */
    private function authorizeMode(ApiContext $context, PostInput $input): void
    {
        if ($input->mode === 'draft') {
            return;
        }

        if (! $context->allows(TeamPermission::PublishPosts)) {
            throw Problem::roleForbidden(TeamPermission::PublishPosts, 'The member who created this key can save drafts, but not schedule or publish.');
        }
    }

    /**
     * Mode "queue". A live post takes the next free slot of each channel,
     * exactly like "Add to queue" in the composer. A test post only borrows
     * the slot's time: the slot stays free for real posts.
     *
     * @throws Throwable
     */
    private function enqueue(ApiContext $context, Post $post): Post
    {
        if ($post->livemode) {
            return $this->queue->handle($context->actor, $post);
        }

        $post->unsetRelations();
        $report = $this->validator->validate($post);

        if (! $report->valid()) {
            throw new PostValidationFailed($report);
        }

        $times = [];
        $missing = [];

        foreach ($post->targets as $target) {
            $slot = $this->nextSlot($context, $target);

            if ($slot === null) {
                $missing[] = $target->channel_id;
            } else {
                $times[$target->id] = $slot;
            }
        }

        if ($missing !== []) {
            throw new NoQueueSlots($missing, 'Some channels of this post have no free queue slot. Add slots with PUT /channels/{channel_id}/queue_slots, or use mode "at".');
        }

        foreach ($times as $targetId => $slot) {
            $post = $this->schedule->handle($context->actor, $post, $slot->toIso8601String(), null, $targetId);
        }

        $post->forceFill(['schedule_mode' => 'queue'])->save();

        return $post;
    }

    /**
     * The next free slot of a target's channel, without taking it.
     */
    private function nextSlot(ApiContext $context, PostTarget $target): ?CarbonImmutable
    {
        $channel = Channel::query()->where('team_id', $context->team->id)->find($target->channel_id);

        return $channel === null ? null : $this->slots->next($channel->setRelation('team', $context->team));
    }

    private function draft(ApiContext $context, PostInput $input): Post
    {
        return DB::transaction(function () use ($context, $input) {
            $post = $this->save->handle($context->actor, $context->team, $input->content);

            $post->forceFill([
                'origin' => 'api',
                'livemode' => $context->livemode(),
                'api_key_id' => $context->key->id,
                'metadata' => $input->metadata,
            ])->save();

            return $post;
        });
    }

    /**
     * Take back a draft whose scheduling was refused: the request failed as
     * a whole, so nothing of it stays.
     */
    private function discard(Post $post): void
    {
        DB::transaction(function () use ($post) {
            PostMedia::query()->where('post_id', $post->id)->delete();
            PostTarget::query()->where('post_id', $post->id)->delete();
            $post->forceDelete();
        });
    }

    /**
     * A failed preflight names each target by its place in the request.
     */
    private function withRequestOrder(Throwable $e, PostInput $input): Throwable
    {
        if ($e instanceof NoQueueSlots) {
            return new Problem('no_queue_slots', Response::HTTP_CONFLICT, $e->getMessage(), [
                'channel_ids' => array_map(fn (string $id) => PublicId::encode(PublicId::CHANNEL, $id), $e->channelIds),
            ]);
        }

        if (! $e instanceof PostValidationFailed || $input->channelOrder === []) {
            return $e;
        }

        return new Problem('preflight_failed', Response::HTTP_UNPROCESSABLE_ENTITY, $e->getMessage(), [
            'issues' => Preflight::issues($e->report, $input->channelOrder),
        ]);
    }
}
