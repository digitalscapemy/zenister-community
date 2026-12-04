<?php

use App\Audit\AuditActor;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/**
 * A workspace that is not the owner's personal one, so it can be deleted.
 */
function sharedWorkspace(User $owner): Team
{
    $team = Team::factory()->create(['name' => 'Acme']);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    return $team;
}

beforeEach(function () {
    Notification::fake();

    $this->owner = User::factory()->create();
    $this->team = sharedWorkspace($this->owner);
    $this->actingAs($this->owner);
});

it('records a workspace being created, with its creator', function () {
    // Only an owner on a paid plan may make another workspace.
    $mine = $this->owner->currentTeam;
    $mine->subscription()->firstOrFail()->update(['gateway' => 'stripe']);
    $mine->forceFill(['limit_overrides' => [Limit::Workspaces->value => ['value' => 5]]])->save();
    app(Entitlements::class)->flush();

    $this->post(route('teams.store'), ['name' => 'Studio North'])->assertSessionHasNoErrors();

    $team = Team::query()->where('name', 'Studio North')->firstOrFail();
    $entry = auditEntry('workspace.created');

    expect($entry->actor_type)->toBe(AuditActor::User)
        ->and($entry->actor_id)->toBe($this->owner->id)
        ->and($entry->team_id)->toBe($team->id)
        ->and($entry->subject_type)->toBe('workspace')
        ->and($entry->changes)->toBe(['name' => 'Studio North', 'personal' => false]);
});

it('records the personal workspace of somebody who registers', function () {
    auth()->logout();

    $this->post(route('register.store'), [
        'name' => 'New Person',
        'email' => 'new@example.com',
        'password' => 'password-123-ABC!',
        'password_confirmation' => 'password-123-ABC!',
        'terms' => '1',
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'new@example.com')->firstOrFail();
    $entry = auditEntry('workspace.created');

    expect($entry->actor_id)->toBe($user->id)
        ->and($entry->changes['personal'])->toBeTrue();
});

it('records a rename, and only when the name really changed', function () {
    $this->patch(route('teams.update', $this->team), ['name' => 'Acme'])->assertSessionHasNoErrors();

    expect(auditEntry('workspace.renamed'))->toBeNull();

    $this->patch(route('teams.update', $this->team), ['name' => 'Acme Studio'])->assertSessionHasNoErrors();

    $entry = auditEntry('workspace.renamed');

    expect($entry->team_id)->toBe($this->team->id)
        ->and($entry->changes)->toBe(['from' => 'Acme', 'to' => 'Acme Studio']);
});

it('records a workspace being deleted', function () {
    $this->delete(route('teams.destroy', $this->team), ['name' => 'Acme'])->assertSessionHasNoErrors();

    $entry = auditEntry('workspace.deleted');

    // The purge job runs at once here (sync queue): the workspace is gone, not only soft-deleted.
    expect($this->team->fresh())->toBeNull()
        ->and($entry->team_id)->toBe($this->team->id)
        ->and($entry->actor_id)->toBe($this->owner->id)
        ->and($entry->changes)->toBe(['name' => 'Acme', 'members' => 1]);
});

it('records an invitation, its cancellation, and the member joining', function () {
    // The default plan seats one person.
    $this->team->forceFill(['limit_overrides' => ['members.max' => ['value' => 5]]])->save();
    app(Entitlements::class)->flush();

    $this->post(route('teams.invitations.store', $this->team), ['email' => 'guest@example.com', 'role' => TeamRole::Editor->value])
        ->assertSessionHasNoErrors();

    $invited = auditEntry('workspace.member.invited');

    expect($invited->team_id)->toBe($this->team->id)
        ->and($invited->actor_id)->toBe($this->owner->id)
        ->and($invited->changes)->toBe(['email' => 'guest@example.com', 'role' => 'editor']);

    $invitation = TeamInvitation::query()->sole();
    $guest = User::factory()->create(['email' => 'guest@example.com']);

    $this->actingAs($guest)->post(route('invitations.accept', $invitation))->assertSessionHasNoErrors();

    $joined = auditEntry('workspace.member.joined');

    expect($joined->actor_id)->toBe($guest->id)
        ->and($joined->team_id)->toBe($this->team->id)
        ->and($joined->changes)->toMatchArray(['email' => 'guest@example.com', 'role' => 'editor', 'invited_by' => $this->owner->id]);

    $this->actingAs($this->owner)
        ->post(route('teams.invitations.store', $this->team), ['email' => 'other@example.com', 'role' => TeamRole::Viewer->value]);

    $second = TeamInvitation::query()->where('email', 'other@example.com')->sole();

    $this->delete(route('teams.invitations.destroy', [$this->team, $second]))->assertSessionHasNoErrors();

    expect(auditEntry('workspace.invitation.cancelled')?->changes)->toBe(['email' => 'other@example.com', 'role' => 'viewer']);
});

it('records a role change, a removal and a member leaving', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member, ['role' => TeamRole::Editor->value]);

    $this->patch(route('teams.members.update', [$this->team, $member]), ['role' => TeamRole::Admin->value])
        ->assertSessionHasNoErrors();

    $changed = auditEntry('workspace.member.role_changed');

    expect($changed->team_id)->toBe($this->team->id)
        ->and($changed->subject_type)->toBe('user')
        ->and($changed->subject_id)->toBe((string) $member->id)
        ->and($changed->changes)->toBe(['email' => $member->email, 'from' => 'editor', 'to' => 'admin']);

    $this->delete(route('teams.members.destroy', [$this->team, $member]))->assertSessionHasNoErrors();

    expect(auditEntry('workspace.member.removed')?->changes)->toBe(['email' => $member->email, 'role' => 'admin']);

    $leaver = User::factory()->create();
    $this->team->members()->attach($leaver, ['role' => TeamRole::Viewer->value]);

    $this->actingAs($leaver)->delete(route('teams.leave', $this->team))->assertSessionHasNoErrors();

    $left = auditEntry('workspace.member.left');

    expect($left->actor_id)->toBe($leaver->id)
        ->and($left->changes)->toBe(['email' => $leaver->email, 'role' => 'viewer']);
});

it('writes nothing when a workspace action is refused', function () {
    $outsider = User::factory()->create();

    $this->actingAs($outsider)
        ->patch(route('teams.update', $this->team), ['name' => 'Taken over'])
        ->assertForbidden();

    expect(auditEntry('workspace.renamed'))->toBeNull();
});
