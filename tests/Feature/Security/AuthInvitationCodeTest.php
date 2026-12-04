<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamRole;
use App\Jobs\SendTeamInvitation;
use App\Models\Plan;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

/*
| The token of an invitation link is stored as a hash, is emailed once, and
| is never shown to the people who can see the list of invitations.
*/

beforeEach(function () {
    // The default plan seats one person; these tests invite a second.
    $plan = Plan::default();
    $plan->update(['entitlements' => [...$plan->entitlements, Limit::Members->value => null]]);
    app(Entitlements::class)->flush();
});

function workspaceWithOwner(): array
{
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Acme']);
    $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

    return [$owner, $team];
}

it('stores only the hash of the emailed token', function () {
    [$owner, $team] = workspaceWithOwner();

    $invitation = TeamInvitation::factory()->create(['team_id' => $team->id, 'invited_by' => $owner->id]);

    expect($invitation->plainCode)->toBeString()->toHaveLength(64)
        ->and($invitation->code)->toBe(hash('sha256', $invitation->plainCode))
        ->and(DB::table('team_invitations')->where('id', $invitation->id)->value('code'))->toBe(hash('sha256', $invitation->plainCode))
        ->and(TeamInvitation::findByCode($invitation->plainCode)?->id)->toBe($invitation->id)
        // What is in the table does not open anything.
        ->and(TeamInvitation::findByCode($invitation->code))->toBeNull();
});

it('emails the token, not the stored hash', function () {
    Notification::fake();

    [$owner, $team] = workspaceWithOwner();

    $this->actingAs($owner)
        ->post(route('teams.invitations.store', $team), ['email' => 'new@example.com', 'role' => TeamRole::Editor->value])
        ->assertSessionHasNoErrors();

    $invitation = TeamInvitation::query()->where('email', 'new@example.com')->firstOrFail();

    Notification::assertSentTo(new AnonymousNotifiable, TeamInvitationNotification::class, function (TeamInvitationNotification $notification) use ($invitation) {
        $url = $notification->toMail(new AnonymousNotifiable)->actionUrl;
        $token = (string) str($url)->after('invitation=');

        return strlen($token) === 64
            && $token !== $invitation->code
            && hash('sha256', $token) === $invitation->code;
    });
});

it('shows the invitation on the login page for the emailed token and not for the stored hash', function () {
    [$owner, $team] = workspaceWithOwner();
    $invitation = TeamInvitation::factory()->create(['team_id' => $team->id, 'invited_by' => $owner->id]);

    $this->get(route('login', ['invitation' => $invitation->plainCode]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('teamInvitation.teamName', 'Acme'));

    $this->get(route('login', ['invitation' => $invitation->code]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('teamInvitation', null));
});

it('does not show the token or its hash to members who can see the invitations', function () {
    [$owner, $team] = workspaceWithOwner();
    $invitation = TeamInvitation::factory()->create(['team_id' => $team->id, 'invited_by' => $owner->id, 'role' => TeamRole::Admin]);

    $content = $this->actingAs($owner)->get(route('teams.edit', $team))->assertOk()->getContent();

    expect($content)->not->toContain($invitation->plainCode)
        ->and($content)->not->toContain($invitation->code);
});

it('hashes the codes of invitations that were sent before, and their links keep working', function () {
    [$owner, $team] = workspaceWithOwner();
    $invitation = TeamInvitation::factory()->create(['team_id' => $team->id, 'invited_by' => $owner->id]);

    // As it was stored before the change: the token itself.
    $old = str_repeat('aB3', 21).'x';
    DB::table('team_invitations')->where('id', $invitation->id)->update(['code' => $old]);

    $migration = require database_path('migrations/2026_11_30_300040_hash_team_invitation_codes.php');
    $migration->up();
    // Twice is harmless.
    $migration->up();

    expect(DB::table('team_invitations')->where('id', $invitation->id)->value('code'))->toBe(hash('sha256', $old))
        ->and(TeamInvitation::findByCode($old)?->id)->toBe($invitation->id);
});

it('does not email an invitation that was cancelled while the email waited', function () {
    Notification::fake();

    [$owner, $team] = workspaceWithOwner();
    $invitation = TeamInvitation::factory()->create(['team_id' => $team->id, 'invited_by' => $owner->id]);
    $token = $invitation->plainCode;
    $invitation->delete();

    (new SendTeamInvitation($invitation->id, $token))->handle();

    Notification::assertNothingSent();
});
