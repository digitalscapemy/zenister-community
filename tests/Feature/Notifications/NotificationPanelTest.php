<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Notifications\NotificationCentre;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

beforeEach(function () {
    $this->withoutVite();
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
});

/**
 * Write a notification row for someone, the way the database channel does.
 *
 * @param  array<string, mixed>  $data
 */
function toldInApp(User $user, array $data = [], bool $read = false, ?string $ago = null): DatabaseNotification
{
    /** @var DatabaseNotification $row */
    $row = $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'data' => ['kind' => 'post_failed', 'title' => 'Your post to Ada on X did not go out', 'body' => 'X refused it.', 'url' => null, 'team_id' => null, ...$data],
        'read_at' => $read ? now() : null,
    ]);

    if ($ago !== null) {
        $row->forceFill(['created_at' => now()->sub($ago), 'updated_at' => now()->sub($ago)])->save();
    }

    return $row;
}

/*
| The number on the bell
*/
it('shares the number of unread notifications with every page', function () {
    toldInApp($this->user);
    toldInApp($this->user);
    toldInApp($this->user, read: true);
    toldInApp(User::factory()->create());

    $this->actingAs($this->user)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('notificationsUnread', 2));
});

it('shares zero for someone who has been told nothing', function () {
    $this->actingAs($this->user)->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('notificationsUnread', 0));
});

/*
| The panel
*/
it('lists a person\'s notifications newest first, with where they lead and which workspace they are from', function () {
    $old = toldInApp($this->user, ['title' => 'Older', 'team_id' => $this->team->id, 'url' => "https://zenister.test/app/channels?workspace={$this->team->slug}"], read: true, ago: '2 days');
    $new = toldInApp($this->user, ['kind' => 'usage_limit_near', 'title' => 'Newer', 'body' => null], ago: '1 hour');

    $this->actingAs($this->user)->getJson('/notifications')->assertOk()
        ->assertJsonPath('unread', 1)
        ->assertJsonPath('next', null)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0', [
            'id' => $new->id,
            'kind' => 'usage_limit_near',
            'title' => 'Newer',
            'body' => null,
            'url' => null,
            'workspace' => null,
            'read' => false,
            'created_at' => now()->subHour()->toIso8601String(),
        ])
        ->assertJsonPath('data.1.id', $old->id)
        ->assertJsonPath('data.1.read', true)
        // Always a path on this site, whatever host the stored address has.
        ->assertJsonPath('data.1.url', "/app/channels?workspace={$this->team->slug}")
        ->assertJsonPath('data.1.workspace', ['name' => $this->team->name, 'slug' => $this->team->slug]);
});

it('shows more a page at a time', function () {
    foreach (range(1, 23) as $minutes) {
        toldInApp($this->user, ['title' => "Number {$minutes}"], ago: "{$minutes} minutes");
    }

    $first = $this->actingAs($this->user)->getJson('/notifications')->assertOk()
        ->assertJsonCount(NotificationCentre::PER_PAGE, 'data')
        ->assertJsonPath('data.0.title', 'Number 1')
        ->assertJsonPath('data.19.title', 'Number 20');

    expect($first->json('next'))->toBeString();

    $this->getJson('/notifications?cursor='.urlencode($first->json('next')))->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.title', 'Number 21')
        ->assertJsonPath('data.2.title', 'Number 23')
        ->assertJsonPath('next', null);
});

it('is empty for someone who has been told nothing', function () {
    $this->actingAs($this->user)->getJson('/notifications')->assertOk()
        ->assertExactJson(['data' => [], 'next' => null, 'unread' => 0]);
});

it('still shows rows written before notifications had a title', function () {
    toldInApp($this->user, ['kind' => 'flow_paused', 'title' => null, 'body' => null, 'message' => 'Paused after 10 runs failed in a row.']);
    toldInApp($this->user, ['kind' => 'billing_trial_ending', 'title' => null, 'body' => null], ago: '1 minute');

    $this->actingAs($this->user)->getJson('/notifications')->assertOk()
        ->assertJsonPath('data.0.title', 'Paused after 10 runs failed in a row.')
        ->assertJsonPath('data.0.body', null)
        ->assertJsonPath('data.1.title', 'A trial is about to end');
});

it('neither names nor links to a workspace the person has left', function () {
    $other = Team::factory()->create();
    $other->members()->attach($this->user, ['role' => TeamRole::Editor->value]);

    toldInApp($this->user, ['team_id' => $other->id, 'url' => "https://zenister.test/app/channels?workspace={$other->slug}"]);

    $this->actingAs($this->user)->getJson('/notifications')
        ->assertJsonPath('data.0.workspace.slug', $other->slug)
        ->assertJsonPath('data.0.url', "/app/channels?workspace={$other->slug}");

    $other->memberships()->where('user_id', $this->user->id)->delete();

    $this->getJson('/notifications')->assertOk()
        ->assertJsonPath('data.0.workspace', null)
        ->assertJsonPath('data.0.url', null);
});

it('never hands the panel an address that leaves the site', function (string $stored, ?string $shown) {
    toldInApp($this->user, ['url' => $stored]);

    $this->actingAs($this->user)->getJson('/notifications')->assertJsonPath('data.0.url', $shown);
})->with([
    'another host' => ['https://evil.example/acme/plan?post=1', '/acme/plan?post=1'],
    'protocol-relative' => ['//evil.example/acme', '/acme'],
    'a script' => ['javascript:alert(1)', '/alert(1)'],
    'nothing' => ['', null],
]);

/*
| Marking read
*/
it('marks one notification read', function () {
    $first = toldInApp($this->user);
    $second = toldInApp($this->user);

    $this->actingAs($this->user)->postJson("/notifications/{$first->id}/read")->assertOk()->assertExactJson(['unread' => 1]);

    expect($first->fresh()->read_at)->not->toBeNull()
        ->and($second->fresh()->read_at)->toBeNull();

    // Again changes nothing.
    $this->postJson("/notifications/{$first->id}/read")->assertOk()->assertExactJson(['unread' => 1]);
});

it('marks everything read at once', function () {
    toldInApp($this->user);
    toldInApp($this->user);

    $this->actingAs($this->user)->postJson('/notifications/read-all')->assertOk()->assertExactJson(['unread' => 0]);

    expect($this->user->unreadNotifications()->count())->toBe(0);

    $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->where('notificationsUnread', 0));
});

/*
| Nobody reads or marks anyone else's
*/
it('keeps every person\'s notifications to themselves, also inside one workspace', function () {
    $colleague = User::factory()->create();
    $this->team->members()->attach($colleague, ['role' => TeamRole::Admin->value]);
    $colleague->switchTeam($this->team);

    $mine = toldInApp($this->user, ['title' => 'Mine', 'team_id' => $this->team->id]);
    $theirs = toldInApp($colleague, ['title' => 'Theirs', 'team_id' => $this->team->id]);

    $this->actingAs($colleague);

    // Not in their list, not in their count.
    $this->getJson('/notifications')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $theirs->id)
        ->assertJsonPath('unread', 1);

    // Marking someone else's is the same as marking one that does not exist.
    $this->postJson("/notifications/{$mine->id}/read")->assertNotFound();
    expect($mine->fresh()->read_at)->toBeNull();

    // "Mark all read" stops at their own.
    $this->postJson('/notifications/read-all')->assertOk();

    expect($theirs->fresh()->read_at)->not->toBeNull()
        ->and($mine->fresh()->read_at)->toBeNull();

    $this->actingAs($this->user)->getJson('/notifications')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('unread', 1);
});

it('answers 404 for an ID that is not a notification', function () {
    $this->actingAs($this->user);

    $this->postJson('/notifications/'.Str::uuid().'/read')->assertNotFound();
    $this->postJson('/notifications/1/read')->assertNotFound();
});

it('is closed to anyone who is not signed in', function () {
    $row = toldInApp($this->user);

    $this->getJson('/notifications')->assertUnauthorized();
    $this->postJson('/notifications/read-all')->assertUnauthorized();
    $this->postJson("/notifications/{$row->id}/read")->assertUnauthorized();

    expect($row->fresh()->read_at)->toBeNull();
});

/*
| Housekeeping: read notifications leave after 90 days (the `retention:prune` command, daily)
*/
it('deletes read notifications 90 days after they were read, on the schedule', function () {
    $oldRead = toldInApp($this->user, read: true, ago: '120 days');
    $oldRead->forceFill(['read_at' => now()->subDays(91)])->save();
    $oldUnread = toldInApp($this->user, ago: '200 days');
    $recentRead = toldInApp($this->user, read: true, ago: '120 days');

    $this->artisan('retention:prune', ['--only' => ['notifications']])->assertSuccessful();

    expect(DatabaseNotification::query()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$oldUnread->id, $recentRead->id])->sort()->values()->all());

    $scheduled = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'retention:prune'));

    expect($scheduled)->toHaveCount(1);
});
