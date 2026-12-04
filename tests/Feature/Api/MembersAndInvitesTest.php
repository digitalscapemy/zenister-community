<?php

use App\Api\ApiScope;
use App\Api\Members\MemberAdmin;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Models\AuditLog;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

/*
| Members and invitations through the public API (docs/API.md 4.2): invite,
| list and cancel invitations, change a role, remove a member, with the
| rules of the Workspaces screen.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Notification::fake();

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->key = $this->apiKey($this->user, $this->team);

    $this->memId = fn (int $id) => PublicId::encode(PublicId::MEMBER, $id);
    $this->invId = fn (int $id) => PublicId::encode(PublicId::INVITE, $id);

    // A key of another member of the same workspace.
    $this->keyOf = fn (TeamRole $role, ?array $scopes = null) => $this->apiKey($this->member($this->team, $role), $this->team, $scopes);

    $this->seats = function (?int $members) {
        $this->team->forceFill(['limit_overrides' => [...$this->team->refresh()->limit_overrides, Limit::Members->value => ['value' => $members]]])->save();
        app(Entitlements::class)->flush();
    };

    // Room for everybody, unless a test says otherwise.
    ($this->seats)(null);
});

it('invites someone by email and lists the invitation', function () {
    $response = $this->api($this->key, 'POST', 'invites', ['email' => 'hafiz@example.com', 'role' => 'editor'])
        ->assertCreated()
        ->assertJsonPath('email', 'hafiz@example.com')
        ->assertJsonPath('role', 'editor')
        ->assertJsonPath('status', 'pending')
        ->assertJsonPath('sets', null)
        ->assertJsonPath('invited_by', ($this->memId)($this->user->id))
        ->assertJsonPath('expires_at', '2026-11-21T02:00:00Z')
        ->assertJsonPath('accepted_at', null)
        ->assertJsonPath('created_at', '2026-11-18T02:00:00Z');

    $invitation = TeamInvitation::query()->sole();

    expect($response->json('id'))->toBe(($this->invId)($invitation->id))
        ->and($invitation->team_id)->toBe($this->team->id)
        ->and($invitation->invited_by)->toBe($this->user->id)
        ->and($invitation->role)->toBe(TeamRole::Editor)
        // The code that accepts the invitation is in the email only.
        ->and($response->getContent())->not->toContain($invitation->code)
        ->and(AuditLog::query()->where('action', 'workspace.member.invited')->where('team_id', $this->team->id)->count())->toBe(1);

    Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'hafiz@example.com');

    $this->api($this->key, 'GET', 'invites')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', ($this->invId)($invitation->id))
        ->assertJsonPath('next_cursor', null);
});

it('lists invitations newest first, by status, with a cursor', function () {
    $make = fn (string $email, array $attributes = []) => TeamInvitation::factory()->create(['team_id' => $this->team->id, 'email' => $email, 'role' => TeamRole::Viewer, 'invited_by' => $this->user->id, 'expires_at' => now()->addDays(3), ...$attributes]);

    $make('old@example.com', ['expires_at' => now()->subDay()]);
    $this->travel(1)->minutes();
    $make('joined@example.com', ['accepted_at' => now()]);
    $this->travel(1)->minutes();
    $make('waiting@example.com');

    // Somebody else's workspace is not listed.
    [, $other] = $this->apiWorkspace();
    TeamInvitation::factory()->create(['team_id' => $other->id, 'email' => 'elsewhere@example.com']);

    expect($this->api($this->key, 'GET', 'invites')->assertOk()->json('data.*.email'))->toBe(['waiting@example.com', 'joined@example.com', 'old@example.com'])
        ->and($this->api($this->key, 'GET', 'invites')->json('data.*.status'))->toBe(['pending', 'accepted', 'expired'])
        ->and($this->api($this->key, 'GET', 'invites?status=pending')->json('data.*.email'))->toBe(['waiting@example.com'])
        ->and($this->api($this->key, 'GET', 'invites?status=accepted,expired')->json('data.*.email'))->toBe(['joined@example.com', 'old@example.com']);

    $first = $this->api($this->key, 'GET', 'invites?limit=2')->assertOk()->assertJsonCount(2, 'data');
    expect($this->api($this->key, 'GET', 'invites?limit=2&cursor='.$first->json('next_cursor'))->json('data.*.email'))->toBe(['old@example.com']);

    $this->api($this->key, 'GET', 'invites?status=lost')->assertUnprocessable()->assertJsonPath('errors.0.field', 'status');
    $this->api($this->key, 'GET', 'invites?email=x')->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');
});

it('never invites an owner, nor above the role of the key\'s own member', function () {
    $this->api($this->key, 'POST', 'invites', ['email' => 'boss@example.com', 'role' => 'owner'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'role');

    // An admin invites admins and below.
    $admin = ($this->keyOf)(TeamRole::Admin);
    $this->api($admin, 'POST', 'invites', ['email' => 'second-admin@example.com', 'role' => 'admin'])->assertCreated();

    // An editor has no permission to invite at all: the role is the ceiling of the key.
    $this->api(($this->keyOf)(TeamRole::Editor), 'POST', 'invites', ['email' => 'viewer@example.com', 'role' => 'viewer'])
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden')->assertJsonPath('required_role', 'admin');

    $this->api($this->key, 'POST', 'invites', ['email' => 'not-an-email', 'role' => 'viewer'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'email');
    $this->api($this->key, 'POST', 'invites', ['email' => 'a@example.com', 'role' => 'superuser'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'role');
    $this->api($this->key, 'POST', 'invites', ['email' => 'a@example.com', 'role' => 'viewer', 'sets' => ['A']])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect(TeamInvitation::query()->pluck('email')->all())->toBe(['second-admin@example.com']);
});

it('holds the ceiling of the inviter\'s own role whoever the inviter is', function () {
    // Through the API only admins and owners invite, and the one role above an admin is owner, which nobody
    // hands out. The ceiling itself is the rule of the Workspaces screen and is kept for every role.
    $admin = app(MemberAdmin::class);
    $editor = $this->member($this->team, TeamRole::Editor);
    $viewer = $this->member($this->team, TeamRole::Viewer);
    $membership = $this->team->memberships()->where('user_id', $viewer->id)->sole();

    expect(fn () => $admin->invite($this->team, $editor, 'up@example.com', TeamRole::Admin))->toThrow(Problem::class, 'higher than their own')
        ->and(fn () => $admin->changeRole($this->team, $editor, $membership, TeamRole::Admin))->toThrow(Problem::class, 'higher than their own')
        ->and(fn () => $admin->invite($this->team, $this->user, 'up@example.com', TeamRole::Owner))->toThrow(Problem::class)
        // Somebody who is not in the workspace hands out nothing.
        ->and(fn () => $admin->invite($this->team, User::factory()->create(), 'up@example.com', TeamRole::Viewer))->toThrow(Problem::class, 'higher than their own');

    // At its own level and below it passes.
    expect($admin->invite($this->team, $editor, 'peer@example.com', TeamRole::Editor)->role)->toBe(TeamRole::Editor)
        ->and($admin->changeRole($this->team, $editor, $membership, TeamRole::Contributor)->role)->toBe(TeamRole::Contributor)
        ->and(TeamInvitation::query()->pluck('email')->all())->toBe(['peer@example.com']);
});

it('refuses a second invitation to the same person, and one to a member', function () {
    $first = $this->api($this->key, 'POST', 'invites', ['email' => 'Hafiz@Example.com', 'role' => 'viewer'])->assertCreated();

    $this->api($this->key, 'POST', 'invites', ['email' => 'hafiz@example.com', 'role' => 'editor'])
        ->assertConflict()
        ->assertJsonPath('code', 'already_exists')
        ->assertJsonPath('existing_id', $first->json('id'));

    $member = $this->member($this->team, TeamRole::Viewer);

    $this->api($this->key, 'POST', 'invites', ['email' => strtoupper($member->email), 'role' => 'viewer'])
        ->assertConflict()
        ->assertJsonPath('code', 'already_exists')
        ->assertJsonPath('existing_id', ($this->memId)($member->id));

    // An invitation that ran out no longer stands in the way.
    TeamInvitation::query()->update(['expires_at' => now()->subMinute()]);
    $this->api($this->key, 'POST', 'invites', ['email' => 'hafiz@example.com', 'role' => 'editor'])->assertCreated();
});

it('counts invitations that wait for an answer against the members of the plan', function () {
    // The owner and one more seat.
    ($this->seats)(2);

    $this->api($this->key, 'POST', 'invites', ['email' => 'one@example.com', 'role' => 'viewer'])->assertCreated();

    $this->api($this->key, 'POST', 'invites', ['email' => 'two@example.com', 'role' => 'viewer'])
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'members')
        ->assertJsonPath('used', 1)
        ->assertJsonPath('allowed', 2)
        ->assertJsonPath('upgrade_url', url("/settings/workspaces/{$this->team->slug}/billing").'#plans');

    // Cancelling gives the seat back.
    $this->api($this->key, 'DELETE', 'invites/'.($this->invId)(TeamInvitation::query()->sole()->id))->assertNoContent();
    $this->api($this->key, 'POST', 'invites', ['email' => 'two@example.com', 'role' => 'viewer'])->assertCreated();

    expect(TeamInvitation::query()->pluck('email')->all())->toBe(['two@example.com']);
    Notification::assertSentTimes(TeamInvitationNotification::class, 2);
});

it('cancels an invitation that waits, and not one that was accepted or is someone else\'s', function () {
    $waiting = TeamInvitation::factory()->create(['team_id' => $this->team->id, 'email' => 'waiting@example.com', 'invited_by' => $this->user->id]);
    $accepted = TeamInvitation::factory()->create(['team_id' => $this->team->id, 'email' => 'joined@example.com', 'accepted_at' => now()]);
    [, $other] = $this->apiWorkspace();
    $foreign = TeamInvitation::factory()->create(['team_id' => $other->id]);

    $this->api($this->key, 'DELETE', 'invites/'.($this->invId)($accepted->id))->assertConflict()->assertJsonPath('code', 'invalid_state')->assertJsonPath('current_status', 'accepted');
    $this->api($this->key, 'DELETE', 'invites/'.($this->invId)($foreign->id))->assertNotFound()->assertJsonPath('code', 'resource_not_found');
    $this->api($this->key, 'DELETE', 'invites/'.($this->memId)($waiting->id))->assertNotFound();

    $this->api($this->key, 'DELETE', 'invites/'.($this->invId)($waiting->id))->assertNoContent();
    $this->api($this->key, 'DELETE', 'invites/'.($this->invId)($waiting->id))->assertNotFound();

    expect(TeamInvitation::query()->whereKey($waiting->id)->exists())->toBeFalse()
        ->and(TeamInvitation::query()->whereKey([$accepted->id, $foreign->id])->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'workspace.invitation.cancelled')->count())->toBe(1);
});

it('changes a member\'s role within what the key\'s member may hand out', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $path = 'members/'.($this->memId)($editor->id);

    $this->api($this->key, 'PATCH', $path, ['role' => 'admin'])
        ->assertOk()
        ->assertJsonPath('id', ($this->memId)($editor->id))
        ->assertJsonPath('email', $editor->email)
        ->assertJsonPath('role', 'admin');

    expect($editor->teamRole($this->team))->toBe(TeamRole::Admin)
        ->and(AuditLog::query()->where('action', 'workspace.member.role_changed')->count())->toBe(1);

    // Nobody is made an owner, and the owner's role does not change.
    $this->api($this->key, 'PATCH', $path, ['role' => 'owner'])->assertUnprocessable()->assertJsonPath('errors.0.field', 'role');
    $this->api($this->key, 'PATCH', 'members/'.($this->memId)($this->user->id), ['role' => 'admin'])->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    // An admin's key hands out admin at most, and an editor's key nothing.
    $this->api(($this->keyOf)(TeamRole::Admin), 'PATCH', $path, ['role' => 'viewer'])->assertOk()->assertJsonPath('role', 'viewer');
    $this->api(($this->keyOf)(TeamRole::Editor), 'PATCH', $path, ['role' => 'viewer'])->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    // Not a member of this workspace.
    [$stranger] = $this->apiWorkspace();
    $this->api($this->key, 'PATCH', 'members/'.($this->memId)($stranger->id), ['role' => 'viewer'])->assertNotFound()->assertJsonPath('resource', 'member');
    $this->api($this->key, 'PATCH', $path, ['role' => 'viewer', 'name' => 'x'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');

    expect($this->user->teamRole($this->team))->toBe(TeamRole::Owner)
        ->and($editor->teamRole($this->team))->toBe(TeamRole::Viewer);
});

it('removes a member, whose keys stop working, and never the owner', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $theirKey = $this->apiKey($editor, $this->team);

    $this->api($theirKey, 'GET', 'workspace')->assertOk();

    $this->api($this->key, 'DELETE', 'members/'.($this->memId)($this->user->id))->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    $this->api($this->key, 'DELETE', 'members/'.($this->memId)($editor->id))->assertNoContent();
    $this->api($this->key, 'DELETE', 'members/'.($this->memId)($editor->id))->assertNotFound();

    expect($editor->fresh()->belongsToTeam($this->team))->toBeFalse()
        ->and($editor->fresh()->current_team_id)->not->toBe($this->team->id)
        ->and(AuditLog::query()->where('action', 'workspace.member.removed')->count())->toBe(1);

    // The removed member's key acts with a role that is gone.
    $this->api($theirKey, 'GET', 'members')->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    $this->api($this->key, 'GET', 'members')->assertOk()->assertJsonCount(1, 'data');
});

it('asks for members:write, and lets a test key read but not change anything', function () {
    $editor = $this->member($this->team, TeamRole::Editor);
    $invitation = TeamInvitation::factory()->create(['team_id' => $this->team->id, 'email' => 'waiting@example.com']);

    $writes = [
        ['POST', 'invites', ['email' => 'new@example.com', 'role' => 'viewer']],
        ['DELETE', 'invites/'.($this->invId)($invitation->id), []],
        ['PATCH', 'members/'.($this->memId)($editor->id), ['role' => 'viewer']],
        ['DELETE', 'members/'.($this->memId)($editor->id), []],
    ];

    $readOnly = $this->apiKey($this->user, $this->team, [ApiScope::MembersRead]);
    $test = $this->apiKey($this->user, $this->team, live: false);

    foreach ($writes as [$method, $path, $body]) {
        $this->api($readOnly, $method, $path, $body)->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'members:write');
        $this->api($test, $method, $path, $body)->assertForbidden()->assertJsonPath('code', 'live_key_required');
    }

    // Reading needs members:read and nothing more.
    $this->api($readOnly, 'GET', 'invites')->assertOk()->assertJsonCount(1, 'data');
    $this->api($test, 'GET', 'invites')->assertOk();
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::PostsRead]), 'GET', 'invites')->assertForbidden()->assertJsonPath('required_scope', 'members:read');

    expect($editor->teamRole($this->team))->toBe(TeamRole::Editor)
        ->and(TeamInvitation::query()->count())->toBe(1);

    Notification::assertNothingSent();
});
