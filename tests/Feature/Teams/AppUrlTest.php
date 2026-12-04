<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;

/*
| The app's pages live under /app, in the person's current workspace
| (owner decision 2026-11-25). A link can name one with `?workspace=`.
*/

beforeEach(function () {
    $this->withoutVite();

    $this->user = User::factory()->create();
    $this->personal = $this->user->currentTeam;
    $this->other = Team::factory()->create(['name' => 'Agency']);
    $this->other->members()->attach($this->user, ['role' => TeamRole::Admin->value]);
});

it('opens the app in the current workspace without a workspace in the address', function () {
    expect(route('plan', absolute: false))->toBe('/app/plan')
        ->and(route('channels', absolute: false))->toBe('/app/channels');

    $this->actingAs($this->user)->get('/app/plan')->assertOk();

    expect($this->user->fresh()->current_team_id)->toBe($this->personal->id);
});

it('switches to the workspace a link names', function () {
    $this->actingAs($this->user)->get("/app/channels?workspace={$this->other->slug}")->assertOk();

    expect($this->user->fresh()->current_team_id)->toBe($this->other->id);
});

it('refuses a workspace the person is not a member of', function () {
    $stranger = Team::factory()->create();

    $this->actingAs($this->user)->get("/app/plan?workspace={$stranger->slug}")->assertForbidden();

    expect($this->user->fresh()->current_team_id)->toBe($this->personal->id);
});

it('falls back to the personal workspace when the person left the current one', function () {
    $this->user->forceFill(['current_team_id' => $this->other->id])->save();
    $this->other->members()->detach($this->user);

    $this->actingAs($this->user->fresh())->get('/app/plan')->assertOk();

    expect($this->user->fresh()->current_team_id)->toBe($this->personal->id);
});

it('sends an old address with the workspace in the path to the same page under /app', function () {
    $this->actingAs($this->user)
        ->get("/{$this->other->slug}/posts/new?date=2026-12-01")
        ->assertRedirect("/app/posts/new?date=2026-12-01&workspace={$this->other->slug}")
        ->assertStatus(301);

    $this->actingAs($this->user)->get("/{$this->other->slug}/plan")->assertRedirect("/app/plan?workspace={$this->other->slug}");
});

it('refuses a change sent from a page of the workspace the person has since left in another tab', function () {
    // Neither workspace has the Inbox, so a change that gets through is refused by the plan (402).
    foreach ([$this->personal, $this->other] as $team) {
        $team->forceFill(['limit_overrides' => [Feature::Inbox->value => ['value' => false]]])->save();
    }
    app(Entitlements::class)->flush();

    $this->actingAs($this->user);
    $header = ['X-Zenister-Workspace' => $this->personal->slug];

    // Same workspace: through.
    $this->postJson('/app/inbox/saved-replies', ['title' => 'hi', 'body' => 'Hello'], $header)->assertStatus(402);

    // Another tab switched to the agency.
    $this->user->switchTeam($this->other);

    $this->postJson('/app/inbox/saved-replies', ['title' => 'hi', 'body' => 'Hello'], $header)
        ->assertStatus(409)
        ->assertJsonPath('code', 'workspace_changed');

    $this->post('/app/flows', ['name' => 'x'], [...$header, 'X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location');

    // Reading is fine, and so is a change from a page of the agency.
    $this->getJson('/app/channels', $header)->assertOk();
    $this->postJson('/app/inbox/saved-replies', ['title' => 'hi', 'body' => 'Hello'], ['X-Zenister-Workspace' => $this->other->slug])->assertStatus(402);
});

it('signs in to /app/plan', function () {
    $this->actingAs($this->user)->get('/plan')->assertRedirect('/app/plan');
});
