<?php

use App\Enums\TeamRole;
use App\Models\Channel;
use App\Models\Post;
use App\Models\Team;
use App\Models\User;
use App\Models\UserOnboarding;
use App\Onboarding\Onboarding;
use App\Onboarding\OnboardingStep;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = $this->user->currentTeam;
});

/** Somebody who joined a workspace they do not own. */
function memberOf(Team $team, TeamRole $role): User
{
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => $role->value]);
    $member->switchTeam($team);

    return $member->fresh();
}

it('is only for people who are signed in', function () {
    $this->getJson('/onboarding')->assertUnauthorized();
    $this->postJson('/onboarding/skip', ['step' => 'workspace'])->assertUnauthorized();
    $this->postJson('/onboarding/finish')->assertUnauthorized();
});

it('starts a new person on the channel step: sign-up already made the workspace', function () {
    $this->actingAs($this->user)->getJson('/onboarding')
        ->assertOk()
        ->assertJson([
            'step' => 'channel',
            'finished' => false,
            'workspace' => ['name' => $this->team->name, 'slug' => $this->team->slug, 'timezone' => 'UTC'],
            'timezones' => [],
        ]);

    expect(UserOnboarding::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

it('moves a person saved on the old workspace step on to the channel step', function () {
    UserOnboarding::query()->create(['user_id' => $this->user->id, 'step' => OnboardingStep::Workspace]);

    $this->actingAs($this->user)->getJson('/onboarding')->assertJson(['step' => 'channel', 'finished' => false]);
});

it('saves the workspace name and timezone (the device timezone, sent quietly)', function () {
    $this->actingAs($this->user)
        ->patchJson('/onboarding/workspace', ['name' => 'Kopi Tanjung', 'timezone' => 'Asia/Kuala_Lumpur'])
        ->assertOk()
        ->assertJson([
            'step' => 'channel',
            'finished' => false,
            'workspace' => ['name' => 'Kopi Tanjung', 'timezone' => 'Asia/Kuala_Lumpur'],
            // The long list is only sent while it is being chosen from.
            'timezones' => [],
        ]);

    $team = $this->team->fresh();

    expect($team->name)->toBe('Kopi Tanjung')
        ->and($team->timezone)->toBe('Asia/Kuala_Lumpur')
        // Renaming gives the workspace a new address, which the answer carries.
        ->and($team->slug)->toStartWith('kopi-tanjung');
});

it('refuses a workspace without a name or with a timezone that does not exist', function () {
    $this->actingAs($this->user)
        ->patchJson('/onboarding/workspace', ['name' => '', 'timezone' => 'Mars/Olympus'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'timezone']);

    expect($this->team->fresh()->timezone)->toBe('UTC')
        ->and(app(Onboarding::class)->record($this->user)->step)->toBe(OnboardingStep::Channel);
});

it('lets every step be skipped, one at a time', function () {
    $this->actingAs($this->user);

    $this->getJson('/onboarding')->assertJson(['step' => 'channel', 'finished' => false]);
    $this->postJson('/onboarding/skip', ['step' => 'channel'])->assertOk()->assertJson(['step' => 'post', 'finished' => false]);
    $this->postJson('/onboarding/skip', ['step' => 'post'])->assertOk()->assertJson(['step' => 'done', 'finished' => false]);
    $this->postJson('/onboarding/skip', ['step' => 'done'])->assertOk()->assertJson(['step' => 'done', 'finished' => true]);

    expect($this->team->fresh()->timezone)->toBe('UTC');
});

it('ignores a skip for a step the person is not on', function () {
    $this->actingAs($this->user);

    $this->postJson('/onboarding/skip', ['step' => 'post'])->assertOk()->assertJson(['step' => 'channel']);
    $this->postJson('/onboarding/skip', ['step' => 'nonsense'])->assertUnprocessable();
});

it('resumes where the person left off', function () {
    $this->actingAs($this->user)->postJson('/onboarding/skip', ['step' => 'channel'])->assertOk();

    // Later, in another session.
    $this->app['auth']->forgetGuards();

    $this->actingAs($this->user->fresh())->getJson('/onboarding')->assertOk()->assertJson(['step' => 'post', 'finished' => false]);
});

it('moves past the channel step once a channel is connected', function () {
    $this->actingAs($this->user);

    Channel::factory()->disconnected()->create(['team_id' => $this->team->id]);
    $this->getJson('/onboarding')->assertJson(['step' => 'channel']);

    Channel::factory()->create(['team_id' => $this->team->id]);
    $this->getJson('/onboarding')->assertJson(['step' => 'post', 'finished' => false]);
});

it('finishes by itself once the first post is written', function () {
    $this->actingAs($this->user);
    $this->postJson('/onboarding/skip', ['step' => 'channel']);

    Post::factory()->create(['team_id' => $this->team->id]);

    $this->getJson('/onboarding')->assertJson(['step' => 'done', 'finished' => true]);

    expect(app(Onboarding::class)->record($this->user)->finished_at)->not->toBeNull();
});

it('is not shown again after it is closed', function () {
    $this->actingAs($this->user);

    $this->postJson('/onboarding/finish')->assertOk()->assertJson(['step' => 'done', 'finished' => true]);
    $this->getJson('/onboarding')->assertJson(['finished' => true]);

    // A finished guide stays finished whatever is asked of it afterwards.
    $this->postJson('/onboarding/skip', ['step' => 'done'])->assertJson(['finished' => true]);
    $this->patchJson('/onboarding/workspace', ['name' => 'Later', 'timezone' => 'Asia/Tokyo'])->assertJson(['finished' => true]);

    expect($this->team->fresh()->name)->toBe('Later');
});

it('remembers the place per person, not per workspace', function () {
    $other = User::factory()->create();

    $this->actingAs($this->user)->postJson('/onboarding/finish');

    $this->app['auth']->forgetGuards();

    $this->actingAs($other)->getJson('/onboarding')->assertJson(['step' => 'channel', 'finished' => false]);
});

it('does not ask a member to rename a workspace they cannot change', function () {
    $editor = memberOf($this->team, TeamRole::Editor);

    $this->actingAs($editor)->getJson('/onboarding')->assertOk()->assertJson(['step' => 'post']);

    $this->patchJson('/onboarding/workspace', ['name' => 'Mine now', 'timezone' => 'Asia/Tokyo'])->assertForbidden();

    expect($this->team->fresh()->name)->not->toBe('Mine now');
});

it('goes straight to the closing card for a viewer, who can change nothing', function () {
    $viewer = memberOf($this->team, TeamRole::Viewer);

    $this->actingAs($viewer)->getJson('/onboarding')->assertOk()->assertJson(['step' => 'done', 'finished' => false]);
    $this->postJson('/onboarding/finish')->assertJson(['finished' => true]);
});

it('asks an unverified person to verify first', function () {
    $unverified = User::factory()->unverified()->create();

    $this->actingAs($unverified)->getJson('/onboarding')->assertForbidden();
});
