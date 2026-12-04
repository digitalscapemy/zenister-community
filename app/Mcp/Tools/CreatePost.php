<?php

namespace App\Mcp\Tools;

use App\Actions\Posts\QueuePost as QueuePostAction;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\SchedulePost as SchedulePostAction;
use App\Enums\TeamPermission;
use App\Exceptions\EntitlementException;
use App\Exceptions\Posts\PostException;
use App\Exceptions\Posts\PostValidationFailed;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\PostInput;
use App\Mcp\Support\ToolError;
use App\Models\Channel;
use App\Models\Post;
use App\Posts\PostValidator;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Throwable;

#[IsOpenWorld]
class CreatePost extends ZenisterTool
{
    public const MODES = ['draft', 'at', 'now', 'queue'];

    /** How long a repeated call with the same idempotency_key answers with the first post. */
    private const REPLAY_HOURS = 24;

    protected string $name = 'create_post';

    protected string $title = 'Create post';

    protected string $description = 'Write a post and save it as a draft (the default), schedule it for a time, or publish it now. With schedule mode "at" or "now" the post is checked against every channel first; if anything does not fit, nothing is saved and the issues are returned. Scheduling and publishing need the editor role or higher; a contributor can only save drafts. Publishing shows up on the real social accounts: only use mode "now" when the user asked for it.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            ...PostInput::schema($schema),
            'schedule' => $schema->object([
                'mode' => $schema->string()->enum(self::MODES)->description('"draft" saves without a time, "at" schedules for `at`, "now" publishes right away, "queue" gives each channel the next free slot of its queue.'),
                'at' => $schema->string()->description('When to publish, with an offset: "2026-12-01T09:00:00+08:00". Without an offset it is read as wall clock time in `timezone`.'),
                'timezone' => $schema->string()->description('IANA timezone for a time without an offset. Default: the workspace\'s.'),
            ])->description('Default: {"mode": "draft"}.'),
            'idempotency_key' => $schema->string()->description('Any unique string for this post. Calling again with the same key returns the first post instead of creating another.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            ...PostInput::rules(),
            'schedule' => ['sometimes', 'array'],
            'schedule.mode' => ['sometimes', Rule::in(self::MODES)],
            'schedule.at' => ['sometimes', 'nullable', 'string', 'max:40'],
            'schedule.timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        $mode = $input['schedule']['mode'] ?? (isset($input['schedule']['at']) ? 'at' : 'draft');
        $at = $mode === 'at' ? ($input['schedule']['at'] ?? null) : null;
        $timezone = $input['schedule']['timezone'] ?? null;

        if ($mode === 'at' && ! is_string($at)) {
            throw new ToolError('validation_failed', 'schedule.at is required with mode "at".', 422, ['errors' => [['field' => 'schedule.at', 'message' => 'Give the time to publish at.']]]);
        }

        // Refused before anything is written: only editors and up may give a post a time.
        if ($mode !== 'draft') {
            $context->requirePermission(TeamPermission::PublishPosts, 'schedule or publish posts. They can save a draft for an editor to schedule');
            self::assertFuture($at, ScheduleTime::zone($context->team, $timezone));
        }

        $replayKey = isset($input['idempotency_key'])
            ? 'mcp:create_post:'.$context->team->id.':'.$context->user->id.':'.sha1($input['idempotency_key'])
            : null;

        if ($replayKey !== null && is_string($earlier = Cache::get($replayKey))) {
            $post = Post::query()->where('team_id', $context->team->id)->where('livemode', true)->find($earlier);

            if ($post instanceof Post) {
                return $this->ok('This post was already created by an earlier call with the same idempotency_key.', [
                    ...$this->present($context, $post),
                    'idempotent_replay' => true,
                ]);
            }
        }

        $resolved = app(PostInput::class)->resolve($context, $request);

        $post = $this->save($context, $resolved['data'], $mode !== 'draft');

        if ($replayKey !== null) {
            Cache::put($replayKey, $post->id, now()->addHours(self::REPLAY_HOURS));
        }

        if ($mode !== 'draft') {
            try {
                $post = $mode === 'queue'
                    ? app(QueuePostAction::class)->handle($context->user, $post)
                    : app(SchedulePostAction::class)->handle($context->user, $post, $at, $timezone);
            } catch (Throwable $e) {
                // The content fits (checked above), so this is a limit or a race. The draft is kept.
                $cause = match (true) {
                    $e instanceof PostException => $e->errorCode(),
                    $e instanceof EntitlementException => $e->code(),
                    $e instanceof ValidationException => 'validation_failed',
                    $e instanceof AuthorizationException => 'role_forbidden',
                    default => null,
                };

                if ($cause === null) {
                    report($e);
                }

                throw new ToolError(
                    'saved_as_draft',
                    'The post was saved as a draft but could not be '.($mode === 'now' ? 'published' : 'scheduled').': '
                        .($cause === null ? 'something went wrong on our side.' : $e->getMessage())
                        .' Fix that, then call schedule_post or publish_post with this post_id.',
                    409,
                    ['post_id' => $post->id, 'cause' => $cause ?? 'internal_error'],
                );
            }
        }

        $data = [
            ...$this->present($context, $post),
            'resolved_channels' => array_map(fn (Channel $channel) => ChannelSelector::summary($channel), $resolved['channels'] ?? []),
        ];

        return $this->ok(match ($mode) {
            'now' => 'Publishing now to '.count($data['targets']).' channel(s). Call get_post to see the result on each.',
            'at' => 'Scheduled for '.$data['local_time'].' ('.$data['timezone'].') on '.count($data['targets']).' channel(s).',
            'queue' => 'Added to the queue of '.count($data['targets']).' channel(s); the first goes out at '.$data['local_time'].' ('.$data['timezone'].').',
            default => 'Saved as a draft'.($data['targets'] === [] ? ' with no channels yet.' : ' for '.count($data['targets']).' channel(s).'),
        }, $data);
    }

    /**
     * Save the draft. When it is about to be scheduled it must fit its
     * channels first; if it does not, the draft is not kept.
     *
     * @param  array<string, mixed>  $data
     */
    private function save(McpContext $context, array $data, bool $mustFit): Post
    {
        return DB::transaction(function () use ($context, $data, $mustFit) {
            $post = app(SavePost::class)->handle($context->user, $context->team, $data);
            $post->forceFill(['origin' => 'mcp'])->save();

            if ($mustFit) {
                $report = app(PostValidator::class)->validate($post);

                if (! $report->valid()) {
                    throw new PostValidationFailed($report);
                }
            }

            return $post;
        });
    }

    /**
     * @throws ToolError
     */
    private static function assertFuture(?string $at, string $timezone): void
    {
        if ($at !== null && ScheduleTime::resolve($at, $timezone, 'schedule.at')->isBefore(CarbonImmutable::now()->subMinute())) {
            throw new ToolError(
                'validation_failed',
                'schedule.at has already passed. Call get_workspace for the time right now.',
                422,
                ['errors' => [['field' => 'schedule.at', 'message' => 'That time has already passed.']]],
            );
        }
    }
}
