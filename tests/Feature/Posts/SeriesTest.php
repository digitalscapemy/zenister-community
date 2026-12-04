<?php

use App\Actions\Engine\SettlePost;
use App\Actions\Posts\DeletePost;
use App\Actions\Posts\ReschedulePost;
use App\Actions\Posts\SavePost;
use App\Actions\Posts\UnschedulePost;
use App\Actions\Series\MaterialiseSeries;
use App\Actions\Series\StartSeries;
use App\Actions\Series\StopSeries;
use App\Actions\Series\UpdateSeries;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\TeamRole;
use App\Exceptions\Posts\InvalidPostState;
use App\Models\Post;
use App\Models\PostSeries;
use App\Models\PostTarget;
use App\Posts\SeriesRule;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

/**
 * When the live occurrences of a series go out, oldest first.
 *
 * @return list<string>
 */
function occurrences(PostSeries $series): array
{
    return Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get()
        ->map(fn (Post $post) => $post->occurrence_at->toIso8601ZuluString())
        ->all();
}

/**
 * @param  list<string>  $days  "MM-DD" in 2026
 * @return list<string>
 */
function at(array $days, string $time): array
{
    return array_map(fn (string $day) => "2026-{$day}T{$time}Z", $days);
}

function markPublished(Post $post): void
{
    PostTarget::query()->where('post_id', $post->id)->update(['status' => PostTargetStatus::Published->value, 'published_at' => now()]);
    app(SettlePost::class)->handle($post);
}

beforeEach(function () {
    // Wednesday 18 November 2026, 02:00 UTC = 10:00 in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->planFor($this->team, ['posts.monthly' => 100, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $this->channel = $this->fakeChannel($this->team, ['name' => 'Channel A']);

    // A daily series from tomorrow 09:00 in Kuala Lumpur (01:00 UTC).
    $this->daily = fn (array $repeat = [], string $text = 'Good morning') => app(StartSeries::class)->handle(
        $this->user,
        $this->draft($this->user, $this->team, [$this->channel], $text),
        '2026-11-19T09:00',
        null,
        ['frequency' => 'daily', ...$repeat],
    );
});

/*
| The rule
*/
it('repeats daily, weekly and monthly at a wall clock time', function () {
    $rule = fn (string $frequency, string $start, array $extra = []) => new SeriesRule(...[
        'frequency' => $frequency, 'interval' => 1, 'weekdays' => [], 'monthDay' => null,
        'localTime' => '09:00', 'timezone' => 'Asia/Kuala_Lumpur', 'startsOn' => $start, ...$extra,
    ]);
    $list = fn (SeriesRule $rule, int $limit) => array_map(
        fn (CarbonImmutable $at) => $at->setTimezone($rule->timezone)->format('D Y-m-d H:i'),
        $rule->between(null, CarbonImmutable::parse('2028-01-01'), $limit),
    );

    expect($list($rule('daily', '2026-11-19', ['interval' => 3]), 3))->toBe(['Thu 2026-11-19 09:00', 'Sun 2026-11-22 09:00', 'Wed 2026-11-25 09:00'])
        // Picked on a Tuesday: the first post is the first chosen weekday after it.
        ->and($list($rule('weekly', '2026-11-24', ['weekdays' => [4, 1]]), 4))->toBe(['Thu 2026-11-26 09:00', 'Mon 2026-11-30 09:00', 'Thu 2026-12-03 09:00', 'Mon 2026-12-07 09:00'])
        // Every second week, counted from the week it starts in.
        ->and($list($rule('weekly', '2026-11-18', ['interval' => 2, 'weekdays' => [3, 5]]), 4))->toBe(['Wed 2026-11-18 09:00', 'Fri 2026-11-20 09:00', 'Wed 2026-12-02 09:00', 'Fri 2026-12-04 09:00'])
        // No weekdays chosen: the weekday it starts on.
        ->and($list($rule('weekly', '2026-11-18'), 2))->toBe(['Wed 2026-11-18 09:00', 'Wed 2026-11-25 09:00'])
        // The 31st in a shorter month is its last day.
        ->and($list($rule('monthly', '2027-01-31', ['monthDay' => 31]), 4))->toBe(['Sun 2027-01-31 09:00', 'Sun 2027-02-28 09:00', 'Wed 2027-03-31 09:00', 'Fri 2027-04-30 09:00'])
        ->and($list($rule('monthly', '2026-11-18', ['interval' => 2]), 2))->toBe(['Wed 2026-11-18 09:00', 'Mon 2027-01-18 09:00'])
        // Nothing after the last day.
        ->and($list($rule('daily', '2026-11-19', ['endsOn' => '2026-11-20']), 5))->toBe(['Thu 2026-11-19 09:00', 'Fri 2026-11-20 09:00']);

    expect($rule('weekly', '2026-11-24', ['weekdays' => [4, 1]])->summary())->toBe('Weekly on Mon, Thu at 09:00')
        ->and($rule('daily', '2026-11-19', ['interval' => 3])->summary())->toBe('Every 3 days at 09:00')
        ->and($rule('monthly', '2027-01-31', ['monthDay' => 31])->summary())->toBe('Monthly on day 31 at 09:00');
});

it('keeps the wall clock time across a daylight saving change', function () {
    // New York: the clocks go forward on Sunday 14 March 2027 at 02:00.
    $rule = fn (string $time) => new SeriesRule('daily', 1, [], null, $time, 'America/New_York', '2027-03-13');
    $utc = fn (SeriesRule $rule) => array_map(
        fn (CarbonImmutable $at) => $at->toIso8601ZuluString(),
        $rule->between(null, CarbonImmutable::parse('2027-03-16'), 3),
    );

    expect($utc($rule('09:00')))->toBe(['2027-03-13T14:00:00Z', '2027-03-14T13:00:00Z', '2027-03-15T13:00:00Z'])
        // 02:30 does not exist on the 14th: that day it runs right after the gap.
        ->and($utc($rule('02:30')))->toBe(['2027-03-13T07:30:00Z', '2027-03-14T07:30:00Z', '2027-03-15T06:30:00Z']);
});

/*
| Starting a series, and the rolling window
*/
it('makes the post the first occurrence and writes the next ones ahead of time', function () {
    $series = ($this->daily)();
    $first = Post::query()->where('origin', 'web')->sole();

    expect($series->status)->toBe(PostSeries::ACTIVE)
        ->and($series->frequency)->toBe('daily')
        ->and($series->local_time)->toBe('09:00')
        ->and($series->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($series->starts_on->toDateString())->toBe('2026-11-19')
        ->and($series->created_by)->toBe($this->user->id)
        ->and($series->occurrences_created)->toBe(MaterialiseSeries::MAX_PENDING)
        ->and($first->series_id)->toBe($series->id)
        ->and($first->occurrence_at->toIso8601ZuluString())->toBe('2026-11-19T01:00:00Z')
        ->and($first->series_detached)->toBeFalse()
        ->and($first->status)->toBe(PostStatus::Scheduled)
        // At most ten occurrences of a series wait at a time.
        ->and(occurrences($series))->toBe(at(['11-19', '11-20', '11-21', '11-22', '11-23', '11-24', '11-25', '11-26', '11-27', '11-28'], '01:00:00'))
        ->and(auditEntry('series.created')->subject_id)->toBe($series->id);

    // Every occurrence is an ordinary scheduled post of its own, written from the template.
    $written = Post::query()->where('series_id', $series->id)->where('origin', 'series')->with('targets')->get();

    expect($written)->toHaveCount(9);

    foreach ($written as $post) {
        expect($post->status)->toBe(PostStatus::Scheduled)
            ->and($post->body)->toBe('Good morning')
            ->and($post->author_id)->toBe($this->user->id)
            ->and($post->scheduled_at->equalTo($post->occurrence_at))->toBeTrue()
            ->and($post->targets)->toHaveCount(1)
            ->and($post->targets[0]->channel_id)->toBe($this->channel->id)
            ->and($post->targets[0]->status)->toBe(PostTargetStatus::Scheduled);
    }

    // Like any post, each counts against the month it goes out in.
    expect($this->postsUsed($this->team))->toBe(10);
});

it('starts on the first day the rule allows', function () {
    // Picked on Tuesday the 24th, to repeat on Mondays and Thursdays.
    $post = $this->draft($this->user, $this->team, [$this->channel]);
    $series = app(StartSeries::class)->handle($this->user, $post, '2026-11-24T09:00', null, ['frequency' => 'weekly', 'weekdays' => [1, 4]]);

    expect($post->fresh()->scheduled_at->toIso8601ZuluString())->toBe('2026-11-26T01:00:00Z')
        // Thirty days ahead of now (until 18 December).
        ->and(occurrences($series))->toBe(at(['11-26', '11-30', '12-03', '12-07', '12-10', '12-14', '12-17'], '01:00:00'))
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-11-01')))->toBe(2)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-12-01')))->toBe(5);
});

it('tops the window up as time passes, and running it again changes nothing', function () {
    $series = ($this->daily)();

    $this->artisan('series:materialise')->assertSuccessful();

    expect(Post::query()->count())->toBe(10);

    // Three days later three occurrences have gone by: three more are written.
    $this->travelTo(CarbonImmutable::parse('2026-11-21 02:00:00', 'UTC'));

    $this->artisan('series:materialise')->expectsOutputToContain('Wrote 3 occurrence(s).')->assertSuccessful();
    $this->artisan('series:materialise')->expectsOutputToContain('Wrote 0 occurrence(s).')->assertSuccessful();

    expect(Post::query()->count())->toBe(13)
        ->and(array_slice(occurrences($series), -3))->toBe(at(['11-29', '11-30', '12-01'], '01:00:00'))
        ->and($series->fresh()->occurrences_created)->toBe(13);
});

it('never writes the same occurrence twice, even when it forgets how far it got', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);
    $series = app(StartSeries::class)->handle($this->user, $post, '2026-11-19T09:00', null, ['frequency' => 'weekly']);

    $before = occurrences($series);

    expect($before)->toBe(at(['11-19', '11-26', '12-03', '12-10', '12-17'], '01:00:00'));

    PostSeries::query()->whereKey($series->id)->update(['materialized_until' => null]);

    expect(app(MaterialiseSeries::class)->handle($series->id))->toBe(0)
        ->and(app(MaterialiseSeries::class)->all())->toBe(0)
        ->and(occurrences($series))->toBe($before)
        ->and($series->fresh()->occurrences_created)->toBe(5)
        ->and($this->postsUsed($this->team))->toBe(2);

    // And the database refuses a second post for an occurrence, whatever the code does.
    $twin = $this->draft($this->user, $this->team, [$this->channel]);

    expect(fn () => $twin->forceFill(['series_id' => $series->id, 'occurrence_at' => $post->fresh()->occurrence_at])->save())
        ->toThrow(UniqueConstraintViolationException::class);
});

it('does not write occurrences for time it slept through', function () {
    $series = ($this->daily)(['ends' => ['type' => 'never']]);

    // The scheduler was down for three weeks.
    $this->travelTo(CarbonImmutable::parse('2026-12-09 02:00:00', 'UTC'));

    app(MaterialiseSeries::class)->all();

    expect(array_slice(occurrences($series), 10))->toBe(at(['12-10', '12-11', '12-12', '12-13', '12-14', '12-15', '12-16', '12-17', '12-18', '12-19'], '01:00:00'));
});

/*
| How a series ends
*/
it('stops after a number of occurrences', function () {
    $series = ($this->daily)(['ends' => ['type' => 'after_count', 'count' => 3]]);

    expect(occurrences($series))->toBe(at(['11-19', '11-20', '11-21'], '01:00:00'))
        // Still active while its posts wait, so they can be changed or stopped.
        ->and($series->status)->toBe(PostSeries::ACTIVE)
        ->and($series->max_occurrences)->toBe(3);

    $this->travelTo(CarbonImmutable::parse('2026-11-22 02:00:00', 'UTC'));
    $this->artisan('series:materialise')->assertSuccessful();

    expect(Post::query()->count())->toBe(3)
        ->and($series->fresh()->status)->toBe(PostSeries::ENDED);
});

it('stops on an end date, that day included', function () {
    $series = ($this->daily)(['ends' => ['type' => 'on_date', 'at' => '2026-11-21']]);

    expect(occurrences($series))->toBe(at(['11-19', '11-20', '11-21'], '01:00:00'));

    expect(fn () => ($this->daily)(['ends' => ['type' => 'on_date', 'at' => '2026-11-18']]))->toThrow(ValidationException::class);
    expect(PostSeries::query()->count())->toBe(1);
});

it('refuses a series whose first post is in the past, and a post that already repeats', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    expect(fn () => app(StartSeries::class)->handle($this->user, $post, '2026-11-17T09:00', null, ['frequency' => 'daily']))->toThrow(ValidationException::class);
    expect(PostSeries::query()->count())->toBe(0)
        ->and($post->fresh()->status)->toBe(PostStatus::Draft);

    $series = ($this->daily)();
    $first = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->first();

    expect(fn () => app(StartSeries::class)->handle($this->user, $first, '2026-11-19T09:00', null, ['frequency' => 'daily']))->toThrow(InvalidPostState::class);
});

/*
| The monthly post allowance
*/
it('counts every occurrence against the monthly allowance and keeps the ones that do not fit as drafts', function () {
    $this->planFor($this->team, ['posts.monthly' => 3, 'connectors.allowed' => '*', 'channels.max' => 10]);

    $series = ($this->daily)();
    $posts = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get();

    expect($posts)->toHaveCount(10)
        ->and($posts->take(3)->map(fn (Post $post) => $post->status)->unique()->all())->toBe([PostStatus::Scheduled])
        ->and($posts->skip(3)->map(fn (Post $post) => $post->status)->unique()->values()->all())->toBe([PostStatus::Draft])
        ->and($this->postsUsed($this->team))->toBe(3);

    // Skipping one that was scheduled gives its place back.
    app(DeletePost::class)->handle($this->user, $posts[1]);

    expect($this->postsUsed($this->team))->toBe(2);
});

/*
| Edit one, edit the following
*/
it('changes only future occurrences that nobody touched by hand', function () {
    $series = ($this->daily)();
    $posts = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get();

    // The 21st is edited by hand, the 23rd is moved, the 25th is moved to draft, the 19th has gone out.
    $edited = app(SavePost::class)->handle($this->user, $this->team, ['text' => 'A special morning'], $posts[2]);
    $moved = app(ReschedulePost::class)->handle($this->user, $posts[4], '2026-11-23T14:00');
    $unscheduled = app(UnschedulePost::class)->handle($this->user, $posts[6]);
    markPublished($posts[0]);

    expect($edited->series_detached)->toBeTrue()
        ->and($moved->fresh()->series_detached)->toBeTrue()
        ->and($unscheduled->fresh()->series_detached)->toBeTrue()
        ->and($posts[1]->fresh()->series_detached)->toBeFalse();

    $series = app(UpdateSeries::class)->handle($this->user, $series, ['time' => '18:00']);

    // Kept exactly as they were.
    expect($edited->fresh()->body)->toBe('A special morning')
        ->and($edited->fresh()->scheduled_at->toIso8601ZuluString())->toBe('2026-11-21T01:00:00Z')
        ->and($moved->fresh()->scheduled_at->toIso8601ZuluString())->toBe('2026-11-23T06:00:00Z')
        ->and($unscheduled->fresh()->status)->toBe(PostStatus::Draft)
        ->and($posts[0]->fresh()->status)->toBe(PostStatus::Published)
        // Untouched ones were written again by the new rule; the old posts are gone.
        ->and(Post::withTrashed()->whereKey($posts[1]->id)->exists())->toBeFalse()
        ->and($series->local_time)->toBe('18:00')
        ->and($series->rule()->summary())->toBe('Daily at 18:00');

    $times = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get()
        ->mapWithKeys(fn (Post $post) => [$post->occurrence_at->setTimezone('Asia/Kuala_Lumpur')->format('m-d H:i') => $post->series_detached])
        ->all();

    // No second post on a day that already has a hand-edited or published one.
    expect($times)->toBe([
        '11-19 09:00' => false, // published
        '11-20 18:00' => false,
        '11-21 09:00' => true,
        '11-22 18:00' => false,
        '11-23 09:00' => true,
        '11-24 18:00' => false,
        '11-25 09:00' => true,
        '11-26 18:00' => false,
        '11-27 18:00' => false,
        '11-28 18:00' => false,
    ])
        // 1 published + 2 hand-edited and scheduled + 6 rewritten; the draft holds nothing.
        ->and($this->postsUsed($this->team))->toBe(9)
        ->and(auditEntry('series.updated')->changes['rule'])->toBe(['from' => 'Daily at 09:00', 'to' => 'Daily at 18:00']);
});

it('takes new content from one occurrence for all the following ones', function () {
    $series = ($this->daily)();
    $posts = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get();
    $second = $this->fakeChannel($this->team, ['name' => 'Channel B']);

    $source = app(SavePost::class)->handle($this->user, $this->team, [
        'text' => 'New words',
        'targets' => [['channel_id' => $this->channel->id], ['channel_id' => $second->id, 'text' => 'New words for B']],
    ], $posts[3]);

    app(UpdateSeries::class)->handle($this->user, $series, ['from_post_id' => $source->id]);

    $after = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->with('targets')->get();

    expect($after)->toHaveCount(10)
        ->and($after->pluck('body')->unique()->all())->toBe(['New words'])
        ->and($after->every(fn (Post $post) => $post->targets->count() === 2))->toBeTrue()
        ->and($after[0]->targets->firstWhere('channel_id', $second->id)->body_override)->toBe('New words for B')
        ->and($after[3]->id)->toBe($source->id);

    // A post of another series is not a source.
    $other = ($this->daily)([], 'Another series');
    $foreign = Post::query()->where('series_id', $other->id)->first();

    expect(fn () => app(UpdateSeries::class)->handle($this->user, $series, ['from_post_id' => $foreign->id]))->toThrow(ValidationException::class);
});

it('can change the rule and how it ends, from now on', function () {
    $series = ($this->daily)();

    $series = app(UpdateSeries::class)->handle($this->user, $series, [
        'frequency' => 'weekly',
        'weekdays' => [1, 5],
        'ends' => ['type' => 'on_date', 'at' => '2026-12-04'],
    ]);

    expect($series->rule()->summary())->toBe('Weekly on Mon, Fri at 09:00')
        ->and(occurrences($series))->toBe(at(['11-20', '11-23', '11-27', '11-30', '12-04'], '01:00:00'))
        ->and($series->occurrences_created)->toBe(5)
        ->and($this->postsUsed($this->team, CarbonImmutable::parse('2026-11-01')))->toBe(4);
});

it('pauses and resumes', function () {
    $series = ($this->daily)();

    $series = app(UpdateSeries::class)->handle($this->user, $series, ['status' => 'paused']);

    expect($series->status)->toBe(PostSeries::PAUSED)
        ->and(Post::query()->count())->toBe(0)
        ->and($this->postsUsed($this->team))->toBe(0);

    $this->artisan('series:materialise')->assertSuccessful();

    expect(Post::query()->count())->toBe(0);

    $series = app(UpdateSeries::class)->handle($this->user, $series, ['status' => 'active']);

    expect(Post::query()->count())->toBe(10)
        ->and($series->status)->toBe(PostSeries::ACTIVE);
});

it('does not write a skipped occurrence again', function () {
    $series = ($this->daily)();
    $skipped = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->skip(2)->first();

    app(DeletePost::class)->handle($this->user, $skipped);

    PostSeries::query()->whereKey($series->id)->update(['materialized_until' => null]);
    app(MaterialiseSeries::class)->all();

    // The 21st stays skipped; the window is topped up behind the last one instead.
    expect(occurrences($series))->toBe(at(['11-19', '11-20', '11-22', '11-23', '11-24', '11-25', '11-26', '11-27', '11-28', '11-29'], '01:00:00'))
        ->and($this->postsUsed($this->team))->toBe(10);
});

it('leaves out a channel that was disconnected since', function () {
    $second = $this->fakeChannel($this->team, ['name' => 'Channel B']);
    $post = $this->draft($this->user, $this->team, [$this->channel, $second]);

    $series = app(StartSeries::class)->handle($this->user, $post, '2026-11-19T09:00', null, ['frequency' => 'daily', 'ends' => ['type' => 'after_count', 'count' => 2]]);

    $second->forceFill(['disconnected_at' => now()])->save();

    app(UpdateSeries::class)->handle($this->user, $series, ['ends' => ['type' => 'after_count', 'count' => 3]]);

    $last = Post::query()->where('series_id', $series->id)->orderByDesc('occurrence_at')->with('targets')->first();

    expect(occurrences($series))->toHaveCount(3)
        ->and($last->targets->pluck('channel_id')->all())->toBe([$this->channel->id]);
});

/*
| Stopping
*/
it('stops a series: future occurrences that have not gone out are removed', function () {
    $series = ($this->daily)();
    $posts = Post::query()->where('series_id', $series->id)->orderBy('occurrence_at')->get();

    markPublished($posts[0]);
    app(SavePost::class)->handle($this->user, $this->team, ['text' => 'Edited by hand'], $posts[1]);

    $series = app(StopSeries::class)->handle($this->user, $series);

    expect($series->status)->toBe(PostSeries::ENDED)
        // What went out stays; everything else is gone, hand-edited ones included.
        ->and(Post::query()->pluck('id')->all())->toBe([$posts[0]->id])
        ->and(Post::onlyTrashed()->count())->toBe(9)
        ->and($this->postsUsed($this->team))->toBe(1)
        ->and(auditEntry('series.stopped')->changes['occurrences_removed'])->toBe(9);

    // Final: nothing is written again, and it cannot be changed.
    $this->travelTo(CarbonImmutable::parse('2026-11-25 02:00:00', 'UTC'));
    $this->artisan('series:materialise')->assertSuccessful();

    expect(Post::query()->count())->toBe(1);
    expect(fn () => app(UpdateSeries::class)->handle($this->user, $series, ['status' => 'active']))->toThrow(InvalidPostState::class);
});

/*
| Permissions and workspace isolation
*/
it('only lets members who may publish start, change or stop a series', function () {
    $series = ($this->daily)();

    foreach ([TeamRole::Viewer, TeamRole::Contributor] as $role) {
        $member = $this->member($this->team, $role);

        expect(fn () => app(UpdateSeries::class)->handle($member, $series, ['time' => '18:00']))->toThrow(AuthorizationException::class);
        expect(fn () => app(StopSeries::class)->handle($member, $series))->toThrow(AuthorizationException::class);
    }

    $contributor = $this->member($this->team, TeamRole::Contributor);
    $own = $this->draft($contributor, $this->team, [$this->channel]);

    expect(fn () => app(StartSeries::class)->handle($contributor, $own, '2026-11-19T09:00', null, ['frequency' => 'daily']))->toThrow(AuthorizationException::class);

    expect($series->fresh()->status)->toBe(PostSeries::ACTIVE)
        ->and($series->fresh()->local_time)->toBe('09:00')
        ->and(PostSeries::query()->count())->toBe(1)
        ->and(Post::query()->where('series_id', $series->id)->count())->toBe(10);

    // An editor may.
    $editor = $this->member($this->team, TeamRole::Editor);

    expect(app(StopSeries::class)->handle($editor, $series)->status)->toBe(PostSeries::ENDED);
});

it('keeps writing when the person who made the series can no longer publish', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $post = $this->draft($editor, $this->team, [$this->channel]);
    $series = app(StartSeries::class)->handle($editor, $post, '2026-11-19T09:00', null, ['frequency' => 'daily']);

    $this->team->members()->detach($editor);

    $this->travelTo(CarbonImmutable::parse('2026-11-20 02:00:00', 'UTC'));
    app(MaterialiseSeries::class)->all();

    // Written as the workspace's owner instead.
    $latest = Post::query()->where('series_id', $series->id)->orderByDesc('occurrence_at')->first();

    expect($latest->occurrence_at->toIso8601ZuluString())->toBe('2026-11-30T01:00:00Z')
        ->and($latest->author_id)->toBe($this->user->id)
        ->and($latest->status)->toBe(PostStatus::Scheduled);
});

it('serves repeat over JSON and marks every occurrence on Plan', function () {
    $this->actingAs($this->user);
    $posts = '/app/posts';
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $response = $this->postJson("{$posts}/{$post->id}/repeat", [
        'at' => '2026-11-24T09:00',
        'repeat' => ['frequency' => 'weekly', 'weekdays' => [1, 4], 'ends' => ['type' => 'after_count', 'count' => 4]],
    ])->assertCreated();

    $series = PostSeries::query()->sole();

    $response->assertJsonPath('post.id', $post->id)
        ->assertJsonPath('post.status', 'scheduled')
        ->assertJsonPath('post.scheduled_at', '2026-11-26T01:00:00+00:00')
        ->assertJsonPath('post.series.id', $series->id)
        ->assertJsonPath('post.series.summary', 'Weekly on Mon, Thu at 09:00')
        ->assertJsonPath('post.series.occurrence_at', '2026-11-26T01:00:00+00:00')
        ->assertJsonPath('post.series.detached', false)
        ->assertJsonPath('post.series.can', ['update' => true, 'stop' => true])
        ->assertJsonPath('series.status', 'active')
        ->assertJsonPath('series.frequency', 'weekly')
        ->assertJsonPath('series.weekdays', [1, 4])
        ->assertJsonPath('series.time', '09:00')
        ->assertJsonPath('series.timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('series.ends', ['type' => 'after_count', 'count' => 4, 'at' => null])
        ->assertJsonPath('series.occurrences_created', 4);

    $this->getJson("{$posts}?order=asc")->assertOk()
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.3.series.id', $series->id)
        ->assertJsonPath('data.3.origin', 'series');

    // A post that does not repeat says so.
    $plain = $this->draft($this->user, $this->team, [$this->channel]);
    $this->getJson("{$posts}/{$plain->id}")->assertOk()->assertJsonPath('post.series', null);

    $this->patchJson("/app/series/{$series->id}", ['time' => '07:30'])->assertOk()
        ->assertJsonPath('series.time', '07:30')
        ->assertJsonPath('series.summary', 'Weekly on Mon, Thu at 07:30');

    $this->getJson("/app/series/{$series->id}")->assertOk()->assertJsonPath('series.id', $series->id);

    $this->deleteJson("/app/series/{$series->id}")->assertOk()
        ->assertJsonPath('series.status', 'ended')
        ->assertJsonPath('series.can', ['update' => false, 'stop' => false]);

    expect(Post::query()->where('series_id', $series->id)->count())->toBe(0);

    $this->patchJson("/app/series/{$series->id}", ['time' => '08:00'])->assertStatus(409)->assertJsonPath('code', 'invalid_state');

    // The shape of a rule is checked before anything is written.
    $this->postJson("{$posts}/{$plain->id}/repeat", ['at' => '2026-11-24T09:00', 'repeat' => ['frequency' => 'yearly']])->assertStatus(422);
    $this->postJson("{$posts}/{$plain->id}/repeat", ['at' => '2026-11-24T09:00', 'repeat' => ['frequency' => 'weekly', 'weekdays' => [9]]])->assertStatus(422);
    $this->postJson("{$posts}/{$plain->id}/repeat", ['at' => '2026-11-24T09:00', 'repeat' => ['frequency' => 'daily', 'ends' => ['type' => 'after_count']]])->assertStatus(422);

    expect(PostSeries::query()->count())->toBe(1);
});

it('keeps one workspace out of another workspace\'s series', function () {
    $series = ($this->daily)();
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    [$stranger, $theirs] = $this->workspace();
    $this->actingAs($stranger);

    $this->getJson("/app/series/{$series->id}")->assertNotFound();
    $this->patchJson("/app/series/{$series->id}", ['time' => '18:00'])->assertNotFound();
    $this->deleteJson("/app/series/{$series->id}")->assertNotFound();
    $this->postJson("/app/posts/{$post->id}/repeat", ['at' => '2026-11-24T09:00', 'repeat' => ['frequency' => 'daily']])->assertNotFound();
    $this->deleteJson("/app/series/{$series->id}?workspace={$this->team->slug}")->assertForbidden();

    // Nor through the action, whatever role they hold in their own workspace.
    expect(fn () => app(StopSeries::class)->handle($stranger, $series))->toThrow(AuthorizationException::class);
    expect(fn () => app(StartSeries::class)->handle($stranger, $post, '2026-11-24T09:00', null, ['frequency' => 'daily']))->toThrow(AuthorizationException::class);

    expect($series->fresh()->status)->toBe(PostSeries::ACTIVE)
        ->and($series->fresh()->local_time)->toBe('09:00')
        ->and(Post::query()->where('series_id', $series->id)->count())->toBe(10)
        ->and($post->fresh()->series_id)->toBeNull();
});
