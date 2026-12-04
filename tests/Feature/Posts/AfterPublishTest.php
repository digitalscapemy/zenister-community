<?php

use App\Actions\Engine\StartAfterPublish;
use App\Actions\Posts\SavePost;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Flows\RunStatus;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Post;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

/*
| The composer's "after it is published" (posts.options.after_publish),
| carried out by the Flows machinery once a target went out. The platform
| is the scripted one, which writes down every comment and delete.
*/
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);
});

/** Publish a post with after-publish actions on the test channel through the real engine. */
function publishWith($test, array $afterPublish, string $text = 'Hello world', ?array $channels = null): PostTarget
{
    $post = $test->scheduled($test->user, $test->team, $channels ?? [$test->channel], '+1 hour', $text, ['after_publish' => $afterPublish]);
    $test->makeDue($post);
    $test->tick();

    return $test->target($post, $test->channel)->refresh();
}

/** The after-publish runs of the workspace, by the action they carry. */
function afterRuns($test): array
{
    return FlowRun::query()->where('team_id', $test->team->id)->orderBy('created_at')->orderBy('id')->get()
        ->keyBy(fn (FlowRun $run) => (string) last(explode(':', $run->trigger_key)))
        ->all();
}

it('adds the first comment right after the post went out, as the post\'s author', function () {
    $target = publishWith($this, ['first_comment' => ['text' => 'More at acme.io · {{channel.name}}']]);

    $run = afterRuns($this)['first_comment'];
    $carrier = Flow::onlyTrashed()->where('team_id', $this->team->id)->sole();

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($this->platform->comments)->toBe([['post' => $target->external_id, 'text' => 'More at acme.io · Ada on X']])
        ->and($run->status)->toBe(RunStatus::Succeeded)
        ->and($run->trigger_key)->toBe("after_publish:{$target->id}:first_comment")
        ->and($run->flow_id)->toBe($carrier->id)
        ->and($run->steps[0]['output'])->toMatchArray(['comment_id' => 'comment-1', 'post_id' => $target->post_id])
        // The carrier is not a flow anybody made: no list or limit of Flows sees it.
        ->and($carrier->recipe_key)->toBe(StartAfterPublish::RECIPE)
        ->and($carrier->created_by)->toBe($this->user->id)
        ->and(Flow::query()->where('team_id', $this->team->id)->count())->toBe(0);
});

it('starts nothing twice when the same target is announced again', function () {
    $target = publishWith($this, ['first_comment' => ['text' => 'First!']]);

    expect(app(StartAfterPublish::class)->handle($target->id))->toBe([])
        ->and($this->platform->comments)->toHaveCount(1)
        ->and(FlowRun::query()->count())->toBe(1)
        ->and(Flow::withTrashed()->count())->toBe(1);
});

it('runs each wish once per channel, and one carrier serves the whole workspace', function () {
    $second = $this->fakeChannel($this->team, ['name' => 'Second']);

    publishWith($this, ['first_comment' => ['text' => 'First!']], channels: [$this->channel, $second]);

    expect($this->platform->comments)->toHaveCount(2)
        ->and(FlowRun::query()->where('status', RunStatus::Succeeded->value)->count())->toBe(2)
        ->and(Flow::withTrashed()->count())->toBe(1);
});

it('writes down why a channel got no first comment instead of trying', function () {
    // The plain scripted platform cannot comment.
    $this->fakePlatform();

    $target = publishWith($this, ['first_comment' => ['text' => 'First!']]);
    $run = afterRuns($this)['first_comment'];

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($run->status)->toBe(RunStatus::Skipped)
        ->and($run->error)->toBe('Zenister cannot add a first comment on X.')
        ->and($run->resume_at)->toBeNull();
});

it('keeps the post published and says what the platform said when the comment is refused', function () {
    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment: duplicate content.');

    $target = publishWith($this, ['first_comment' => ['text' => 'First!'], 'delete_after' => ['days' => 2]]);
    $runs = afterRuns($this);

    expect($target->status)->toBe(PostTargetStatus::Published)
        ->and($target->post->fresh()->status)->toBe(PostStatus::Published)
        ->and($runs['first_comment']->status)->toBe(RunStatus::Failed)
        ->and($runs['first_comment']->steps[0]['error'])->toBe(['code' => 'platform_error', 'message' => 'X refused the comment: duplicate content.'])
        // One wish failing does not stop another.
        ->and($runs['delete']->status)->toBe(RunStatus::Waiting);
});

it('tries a rate-limited comment again, and never one whose outcome is unknown', function () {
    $this->platform->commentError = new ConnectorException(ErrorKind::RateLimited, 'X is limiting requests.');

    publishWith($this, ['first_comment' => ['text' => 'First!']]);
    $run = afterRuns($this)['first_comment'];

    expect($run->status)->toBe(RunStatus::Waiting)->and($this->platform->comments)->toBe([]);

    $this->platform->commentError = null;
    $this->travel(3)->minutes();
    $this->artisan('flows:run')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)->and($this->platform->comments)->toHaveCount(1);

    // A timeout: the comment may have gone out, so it is not said again.
    $this->platform->comments = [];
    $this->platform->commentError = new ConnectorException(ErrorKind::Transient, 'X did not answer.');

    publishWith($this, ['first_comment' => ['text' => 'Second!']], 'Another post');

    expect(FlowRun::query()->where('status', RunStatus::Failed->value)->count())->toBe(1)
        ->and(FlowRun::query()->where('status', RunStatus::Waiting->value)->count())->toBe(0);
});

it('posts the copy after the hours asked for, through the scheduled command, and the copy asks for nothing more', function () {
    $target = publishWith($this, ['repost_after_hours' => 24, 'first_comment' => ['text' => 'First!']], 'Evergreen tip');
    $run = afterRuns($this)['repost'];

    expect($run->status)->toBe(RunStatus::Waiting)
        ->and($run->resume_at->toIso8601String())->toBe($target->published_at->addHours(24)->toIso8601String())
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(1);

    // The delay lives in the row: too early, nothing happens.
    $this->travel(23)->hours();
    $this->artisan('flows:run')->expectsOutputToContain('Queued 0 run(s)')->assertSuccessful();

    $this->travel(61)->minutes();
    $this->artisan('flows:run')->expectsOutputToContain('Queued 1 run(s)')->assertSuccessful();

    $copy = Post::query()->where('team_id', $this->team->id)->where('id', '!=', $target->post_id)->sole();

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and($copy->body)->toBe('Evergreen tip')
        ->and($copy->author_id)->toBe($this->user->id)
        ->and($copy->options['after_publish'] ?? null)->toBeNull()
        ->and($copy->metadata['flow']['repost_of'])->toBe($target->post_id);

    // The copy goes out and sets off nothing: no second comment, no second copy.
    $this->tick();

    expect($this->target($copy)->refresh()->status)->toBe(PostTargetStatus::Published)
        ->and($this->platform->comments)->toHaveCount(1)
        ->and(FlowRun::query()->count())->toBe(2)
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(2);
});

it('takes the post down after the days asked for, once', function () {
    $target = publishWith($this, ['delete_after' => ['days' => 2]], 'Flash sale today');
    $run = afterRuns($this)['delete'];

    expect($run->status)->toBe(RunStatus::Waiting)
        ->and($run->resume_at->toIso8601String())->toBe($target->published_at->addHours(48)->toIso8601String())
        ->and($this->platform->deleted)->toBe([]);

    $this->travel(49)->hours();
    $this->artisan('flows:run')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)
        ->and($this->platform->deleted)->toBe([$target->external_id])
        ->and($target->fresh()->status)->toBe(PostTargetStatus::Removed);

    $this->artisan('flows:run')->assertSuccessful();
    expect($this->platform->deleted)->toHaveCount(1);
});

it('takes the post down on a date read in the workspace\'s timezone', function () {
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();

    publishWith($this, ['delete_after' => ['at' => '2026-12-01T09:00']]);
    $run = afterRuns($this)['delete'];

    // 09:00 in Kuala Lumpur is 01:00 UTC.
    expect($run->status)->toBe(RunStatus::Waiting)
        ->and($run->resume_at->utc()->toDateTimeString())->toBe('2026-12-01 01:00:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-01 01:01:00', 'UTC'));
    $this->artisan('flows:run')->assertSuccessful();

    expect($run->fresh()->status)->toBe(RunStatus::Succeeded)->and($this->platform->deleted)->toHaveCount(1);
});

it('does not delete a post that went out after its delete date, or on a platform that cannot delete', function () {
    publishWith($this, ['delete_after' => ['at' => '2026-11-01T09:00']]);

    $late = afterRuns($this)['delete'];

    expect($late->status)->toBe(RunStatus::Skipped)
        ->and($late->error)->toContain('had already passed')
        ->and($this->platform->deleted)->toBe([]);

    FlowRun::query()->delete();
    $this->platform->canDelete = false;

    publishWith($this, ['delete_after' => ['days' => 1]], 'Another post');

    $run = afterRuns($this)['delete'];

    expect($run->status)->toBe(RunStatus::Skipped)->and($run->error)->toBe('Zenister cannot delete posts on X.');

    $this->travel(2)->days();
    $this->artisan('flows:run')->assertSuccessful();

    expect($this->platform->deleted)->toBe([]);
});

it('starts nothing for a post without wishes or a simulated (test mode) post', function () {
    $post = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour', 'Plain');
    $this->makeDue($post);
    $this->tick();

    $simulated = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour', 'Simulated', ['after_publish' => ['first_comment' => ['text' => 'First!']]]);
    $simulated->forceFill(['livemode' => false])->save();
    $this->makeDue($simulated);
    $this->tick();

    expect($this->target($simulated)->refresh()->status)->toBe(PostTargetStatus::Published)
        ->and(FlowRun::query()->count())->toBe(0)
        ->and(Flow::withTrashed()->count())->toBe(0)
        ->and($this->platform->comments)->toBe([]);
});

it('tells the composer what each channel can do after publishing', function () {
    $this->actingAs($this->user)
        ->getJson('/app/posts/composer')
        ->assertOk()
        ->assertJsonPath('channels.0.features.after_publish', ['first_comment' => true, 'repost' => true, 'delete' => true]);

    $this->platform->canDelete = false;
    $support = app(StartAfterPublish::class)->supportFor('x');

    expect($support)->toBe(['first_comment' => true, 'repost' => true, 'delete' => false])
        ->and(app(StartAfterPublish::class)->supportFor('nowhere'))->toBe(['first_comment' => false, 'repost' => false, 'delete' => false]);
});

it('lets a contributor save a post whose after-publish actions they did not change', function () {
    $contributor = $this->member($this->team, TeamRole::Contributor);
    $mine = $this->draft($contributor, $this->team, [$this->channel]);

    // An editor adds the wish; the contributor's composer then sends the whole draft back.
    app(SavePost::class)->handle($this->user, $this->team, ['after_publish' => ['first_comment' => ['text' => 'Link in bio']]], $mine);

    $saved = app(SavePost::class)->handle($contributor, $this->team, ['text' => 'Edited', 'after_publish' => ['first_comment' => ['text' => 'Link in bio']]], $mine->fresh());

    expect($saved->body)->toBe('Edited')
        ->and($saved->options['after_publish'])->toBe(['first_comment' => ['text' => 'Link in bio']])
        ->and(fn () => app(SavePost::class)->handle($contributor, $this->team, ['after_publish' => ['first_comment' => ['text' => 'Changed']]], $saved))->toThrow(AuthorizationException::class);
});
