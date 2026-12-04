<?php

namespace App\Posts;

use App\Actions\Engine\StartAfterPublish;
use App\Flows\RunStatus;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\Team;
use Illuminate\Support\Collection;

/**
 * How the composer's "after it is published" went for each channel of a
 * post: the first comment, the repost, the delete later. They are runs of
 * the Flows machinery under a carrier flow no screen lists
 * (StartAfterPublish), so this is the one place that finds them again and
 * says them in a post's own words.
 *
 * The shape is `PostAfterPublishRun` in `resources/js/types/posts.ts`.
 */
class AfterPublishOutcomes
{
    /** In the order they are shown, which is also the order they happen in. */
    public const ACTIONS = [StartAfterPublish::FIRST_COMMENT, StartAfterPublish::REPOST, StartAfterPublish::DELETE];

    private const LABELS = [
        StartAfterPublish::FIRST_COMMENT => 'First comment',
        StartAfterPublish::REPOST => 'Post again',
        StartAfterPublish::DELETE => 'Delete later',
    ];

    /** How many trigger keys go into one lookup. */
    private const CHUNK = 500;

    /**
     * The runs of these posts' targets, in two lookups inside the workspace.
     *
     * @param  Collection<int, Post>  $posts  With their targets loaded.
     * @return array<string, list<FlowRun>> By target, in the order of ACTIONS.
     */
    public function forPosts(Team $team, Collection $posts): array
    {
        $keys = [];

        foreach ($posts as $post) {
            $asked = $post->options['after_publish'] ?? null;

            if (! is_array($asked) || $asked === []) {
                continue;
            }

            foreach ($post->targets as $target) {
                // Nothing is started before a target went out.
                if ($target->published_at === null) {
                    continue;
                }

                foreach (self::ACTIONS as $action) {
                    $keys[self::key($target->id, $action)] = $target->id;
                }
            }
        }

        if ($keys === []) {
            return [];
        }

        $carriers = Flow::withTrashed()
            ->where('team_id', $team->id)
            ->where('recipe_key', StartAfterPublish::RECIPE)
            ->pluck('id');

        if ($carriers->isEmpty()) {
            return [];
        }

        $found = [];

        foreach (array_chunk(array_keys($keys), self::CHUNK) as $chunk) {
            $runs = FlowRun::query()
                ->where('team_id', $team->id)
                ->whereIn('flow_id', $carriers->all())
                ->whereIn('trigger_key', $chunk)
                ->get();

            foreach ($runs as $run) {
                $found[$keys[$run->trigger_key]][self::action($run)] = $run;
            }
        }

        $byTarget = [];

        foreach ($found as $targetId => $runs) {
            foreach (self::ACTIONS as $action) {
                if (isset($runs[$action])) {
                    $byTarget[$targetId][] = $runs[$action];
                }
            }
        }

        return $byTarget;
    }

    /**
     * One run as a post shows it.
     *
     * @return array{id: string, action: string, label: string, status: string, message: string|null, until: string|null, finished_at: string|null, can: array{retry: bool}}
     */
    public static function present(FlowRun $run, bool $canRetry): array
    {
        $action = (string) self::action($run);

        $status = match ($run->status) {
            RunStatus::Succeeded => 'done',
            RunStatus::Failed => 'failed',
            RunStatus::Skipped => 'skipped',
            RunStatus::Waiting => 'waiting',
            default => 'running',
        };

        // While it waits to be tried again, the step still holds what the platform said.
        $stepError = $run->steps[$run->current_step]['error']['message'] ?? null;

        return [
            'id' => $run->id,
            'action' => $action,
            'label' => self::LABELS[$action] ?? 'After publish',
            'status' => $status,
            // Why it failed, or why it was not tried at all.
            'message' => match ($status) {
                'failed', 'skipped' => $run->error,
                'waiting' => is_string($stepError) ? $stepError : null,
                default => null,
            },
            'until' => $status === 'waiting' ? $run->resume_at?->toIso8601String() : null,
            'finished_at' => $run->finished_at?->toIso8601String(),
            'can' => ['retry' => $status === 'failed' && $canRetry],
        ];
    }

    public static function key(string $targetId, string $action): string
    {
        return "after_publish:{$targetId}:{$action}";
    }

    /**
     * The action a run carries (`first_comment`, `repost`, `delete`), or
     * null when it is not an after-publish run.
     */
    public static function action(FlowRun $run): ?string
    {
        $parts = explode(':', $run->trigger_key);

        return count($parts) === 3 && $parts[0] === 'after_publish' && in_array($parts[2], self::ACTIONS, true) ? $parts[2] : null;
    }

    /**
     * The target a run belongs to, or null when it is not an after-publish run.
     */
    public static function targetId(FlowRun $run): ?string
    {
        return self::action($run) === null ? null : explode(':', $run->trigger_key)[1];
    }

    public static function label(string $action): string
    {
        return self::LABELS[$action] ?? 'After publish';
    }
}
