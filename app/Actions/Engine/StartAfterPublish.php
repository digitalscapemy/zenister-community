<?php

namespace App\Actions\Engine;

use App\Connectors\Runtime\ConnectorRegistry;
use App\Enums\PostTargetStatus;
use App\Flows\ActionType;
use App\Flows\Contracts\CommentsOnPosts;
use App\Flows\FlowRunner;
use App\Flows\RunStatus;
use App\Flows\TriggerContext;
use App\Flows\TriggerContexts;
use App\Flows\TriggerType;
use App\Jobs\RunFlowJob;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use App\Posts\AfterPublishOutcomes;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Carries out what the composer's "after it is published" asks for
 * (`posts.options.after_publish`), once a target went out: a first comment,
 * the same post again after some hours, taking the post down later.
 *
 * Nothing is built twice. Each wish becomes one run of the Flows machinery
 * (`flow_runs`), with the same action a flow would use (AddFirstCommentStep,
 * RepostAfterStep, DeleteAfterStep) and the same runner (FlowRunner). So a
 * delay is a row with `resume_at` that `flows:run` picks up: it survives a
 * restart, is claimed once, and an action that speaks on a platform is
 * never said twice.
 *
 * The runs hang under a carrier flow that no screen lists: one per
 * workspace and author, kept soft-deleted (so every query of Flows skips
 * it), named by `recipe_key`. The run acts as the post's author while they
 * may still manage flows, else as the workspace's owner (FlowRunner::actor).
 *
 * One run per target and wish (`after_publish:{target}:{wish}`), so a wish
 * that fails does not stop the others, and the event arriving twice starts
 * nothing twice. A wish the platform cannot grant is written down as a
 * skipped run with the reason, and never tried.
 *
 * How each went is shown on the post (App\Posts\AfterPublishOutcomes); one
 * that failed tells the post's author (FlowRunner) and can be tried again
 * from the post (App\Actions\Flows\RetryRun).
 */
class StartAfterPublish
{
    /** `flows.recipe_key` of the carrier flow. FlowRunner lets its runs go on although the flow is soft-deleted. */
    public const RECIPE = 'system.after_publish';

    public const FIRST_COMMENT = 'first_comment';

    public const REPOST = 'repost';

    public const DELETE = 'delete';

    public function __construct(private ConnectorRegistry $registry, private FlowRunner $runner) {}

    /**
     * What a platform can do after a post went out. The composer offers a
     * wish only for channels where this says yes.
     *
     * @return array{first_comment: bool, repost: bool, delete: bool}
     */
    public function supportFor(string $platform): array
    {
        $connector = $this->registry->has($platform) ? $this->registry->get($platform) : null;
        $publishes = $connector !== null && $this->registry->publisher($platform) !== null;

        return [
            self::FIRST_COMMENT => $publishes && $connector instanceof CommentsOnPosts,
            self::REPOST => $publishes,
            self::DELETE => $connector !== null && $publishes && ($connector->manifest()->features['deletePost'] ?? false) === true,
        ];
    }

    /**
     * @return list<FlowRun> The runs written for this target, skipped ones included.
     */
    public function handle(string $targetId): array
    {
        $target = PostTarget::query()->with(['post.team', 'channel'])->find($targetId);

        // A post made with a test API key is a simulation: it sets nothing off.
        if ($target === null || $target->status !== PostTargetStatus::Published || $target->post->trashed() || ! $target->post->livemode) {
            return [];
        }

        $post = $target->post;
        $wishes = $this->wishes($target, $post);

        if ($wishes === []) {
            return [];
        }

        $flow = $this->carrier($post->team, $post->author_id);
        $published = TriggerContexts::forTarget($target, $post, $target->channel, TriggerType::PostPublished);
        $runs = [];

        foreach ($wishes as $wish => [$action, $skip]) {
            $context = new TriggerContext(
                $published->type,
                AfterPublishOutcomes::key($target->id, $wish),
                $action['label'].' on '.$target->channel->name,
                $published->variables,
                $published->facts,
                $published->refs,
                $published->chain,
            );

            $run = $this->start($flow, $context, ['type' => $action['type'], 'config' => $action['config']], $skip);

            if ($run !== null) {
                $runs[] = $run;
            }
        }

        return $runs;
    }

    /**
     * The wishes of the post as flow actions, each with the reason it
     * cannot be granted on this channel (null = it can).
     *
     * @return array<string, array{0: array{type: string, label: string, config: array<string, mixed>}, 1: string|null}>
     */
    private function wishes(PostTarget $target, Post $post): array
    {
        $asked = $post->options['after_publish'] ?? null;

        if (! is_array($asked)) {
            return [];
        }

        $can = $this->supportFor($target->platform);
        $name = $this->registry->has($target->platform) ? $this->registry->get($target->platform)->manifest()->definition->name : $target->platform;
        $wishes = [];

        $text = $asked['first_comment']['text'] ?? null;

        if (is_string($text) && trim($text) !== '') {
            $wishes[self::FIRST_COMMENT] = [
                ['type' => ActionType::AddFirstComment->value, 'label' => 'First comment', 'config' => ['text' => $text]],
                $can[self::FIRST_COMMENT] ? null : "Zenister cannot add a first comment on {$name}.",
            ];
        }

        $hours = $asked['repost_after_hours'] ?? null;

        if (is_numeric($hours) && (int) $hours > 0) {
            $wishes[self::REPOST] = [
                ['type' => ActionType::RepostAfter->value, 'label' => 'Post again', 'config' => ['hours' => (int) $hours]],
                $can[self::REPOST] ? null : "Zenister cannot publish to {$name} right now.",
            ];
        }

        $delete = is_array($asked['delete_after'] ?? null) ? $asked['delete_after'] : [];
        $at = self::moment($delete['at'] ?? null, ScheduleTime::zone($post->team));
        $days = is_numeric($delete['days'] ?? null) ? (int) $delete['days'] : 0;

        if ($at !== null || $days > 0) {
            $wishes[self::DELETE] = [
                [
                    'type' => ActionType::DeleteAfter->value,
                    'label' => 'Delete later',
                    'config' => $at !== null ? ['at' => $at->toIso8601String()] : ['hours' => $days * 24],
                ],
                match (true) {
                    ! $can[self::DELETE] => "Zenister cannot delete posts on {$name}.",
                    // A post that went out late must not be taken down the moment it appears.
                    $at !== null && $at->lessThanOrEqualTo($target->published_at ?? now()) => 'The date to delete this post had already passed when it was published.',
                    default => null,
                },
            ];
        }

        return $wishes;
    }

    /**
     * Write the run, and hand it to a worker unless it is held back. As
     * FlowEngine does for a flow a person made, without the rails that
     * belong to those (runs per hour, conditions).
     *
     * @param  array{type: string, config: array<string, mixed>}  $action
     */
    private function start(Flow $flow, TriggerContext $context, array $action, ?string $skip): ?FlowRun
    {
        $run = new FlowRun;
        $run->forceFill([
            'team_id' => $flow->team_id,
            'flow_id' => $flow->id,
            'flow_version' => $flow->version,
            'trigger_key' => $context->key,
            'depth' => $context->depth(),
            'status' => RunStatus::Pending,
            'context' => $context->toArray(),
            'actions' => [$action],
            'steps' => [['type' => $action['type'], 'status' => 'pending']],
            'current_step' => 0,
            'resume_at' => $skip === null ? CarbonImmutable::now() : null,
        ]);

        try {
            // In a transaction of its own: a refused insert must not spoil the caller's.
            DB::transaction(fn () => $run->save());
        } catch (UniqueConstraintViolationException) {
            // This target already has a run for this wish.
            return null;
        }

        if ($skip !== null) {
            return $this->runner->finish($run, RunStatus::Skipped, $skip);
        }

        // A hint for a worker; `flows:run` picks the run up if the job is lost, and when a delay is over.
        RunFlowJob::dispatch($run->id)->afterCommit();

        return $run;
    }

    /**
     * The flow the runs hang under: one per workspace and author, made the
     * first time it is needed. The workspace's row is locked while looking,
     * so two targets published at the same moment share one.
     */
    private function carrier(Team $team, ?int $authorId): Flow
    {
        return DB::transaction(function () use ($team, $authorId) {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $flow = Flow::withTrashed()
                ->where('team_id', $team->id)
                ->where('recipe_key', self::RECIPE)
                ->where('created_by', $authorId)
                ->first();

            if ($flow === null) {
                $flow = new Flow([
                    'team_id' => $team->id,
                    'name' => 'After publish (composer)',
                    'recipe_key' => self::RECIPE,
                    'trigger_type' => TriggerType::PostPublished,
                    'trigger_config' => ['channel_ids' => []],
                    'conditions' => [],
                    'actions' => [],
                    'created_by' => $authorId,
                ]);

                // Soft-deleted from the start: no list, limit or trigger of Flows ever sees it.
                $flow->setAttribute('deleted_at', now());
                $flow->save();
            }

            return $flow->setRelation('team', $team);
        });
    }

    /**
     * A date the composer stored, as a moment. Without an offset it is
     * wall time in the workspace's timezone.
     */
    private static function moment(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $timezone)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
