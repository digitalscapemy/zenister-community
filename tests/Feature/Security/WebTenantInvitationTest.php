<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;

/*
| An invitation is addressed to an email address. Whoever answers it must
| have proved that the address is theirs: an account that merely claims the
| address (registered, never verified) may not join the workspace with it.
*/

beforeEach(function () {
    // The default plan seats one person; these tests are about joining.
    $plan = Plan::default();
    $plan->update(['entitlements' => [...$plan->entitlements, Limit::Members->value => null]]);
    app(Entitlements::class)->flush();
});

function invitedWorkspace(string $email, TeamRole $role = TeamRole::Admin): array
{
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => $email,
        'role' => $role,
        'invited_by' => $owner->id,
    ]);

    return [$team, $invitation];
}

it('does not let an account with an unverified email accept an invitation sent to that email', function () {
    [$team, $invitation] = invitedWorkspace('new.admin@example.com');

    // Anyone can register with an address they do not own.
    $squatter = User::factory()->unverified()->create(['email' => 'new.admin@example.com']);

    $this->actingAs($squatter)
        ->post(route('invitations.accept', $invitation))
        ->assertRedirect(route('verification.notice'));

    expect($squatter->fresh()->belongsToTeam($team))->toBeFalse()
        ->and($invitation->fresh()->accepted_at)->toBeNull();
});

it('does not let an account with an unverified email decline an invitation sent to that email', function () {
    [, $invitation] = invitedWorkspace('new.admin@example.com');

    $squatter = User::factory()->unverified()->create(['email' => 'new.admin@example.com']);

    $this->actingAs($squatter)
        ->delete(route('invitations.decline', $invitation))
        ->assertRedirect(route('verification.notice'));

    expect(TeamInvitation::query()->whereKey($invitation->id)->exists())->toBeTrue();
});

it('still lets the verified owner of the address accept', function () {
    [$team, $invitation] = invitedWorkspace('new.admin@example.com');

    $invited = User::factory()->create(['email' => 'new.admin@example.com']);

    $this->actingAs($invited)
        ->post(route('invitations.accept', $invitation))
        ->assertRedirect(route('plan'));

    expect($invited->fresh()->teamRole($team))->toBe(TeamRole::Admin);
});

it('refuses a verified account with another email, whatever the code', function () {
    [$team, $invitation] = invitedWorkspace('new.admin@example.com');

    $other = User::factory()->create(['email' => 'someone.else@example.com']);

    $this->actingAs($other)
        ->post(route('invitations.accept', $invitation))
        ->assertSessionHasErrors('invitation');

    expect($other->fresh()->belongsToTeam($team))->toBeFalse();
});
