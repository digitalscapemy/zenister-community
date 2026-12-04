<?php

use App\Actions\Account\DeleteAccount;
use App\Api\ApiScope;
use App\Audit\Audit;
use App\Enums\EmailSuppressionReason;
use App\Enums\TeamRole;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\DataExport;
use App\Models\EmailSuppression;
use App\Models\Post;
use App\Models\SocialIdentity;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function pdpaMember(Team $team, TeamRole $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $team->members()->attach($user, ['role' => $role->value]);

    return $user;
}

it('deletes the workspaces a person owns alone together with the account', function () {
    $user = User::factory()->create();
    $personal = $user->personalTeam();
    $solo = Team::factory()->create();
    $solo->members()->attach($user, ['role' => TeamRole::Owner->value]);
    $post = Post::factory()->create(['team_id' => $solo->id, 'author_id' => $user->id]);

    $this->actingAs($user)
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    expect($user->fresh())->toBeNull()
        ->and(Team::withTrashed()->find($personal->id))->toBeNull()
        ->and(Team::withTrashed()->find($solo->id))->toBeNull()
        ->and(Post::withTrashed()->find($post->id))->toBeNull();
});

it('refuses to delete an account that is the only owner of a workspace with other members', function () {
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Harbour Cafe']);
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    pdpaMember($team, TeamRole::Editor);

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), ['password' => 'password'])
        ->assertSessionHasErrors('password');

    expect(session('errors')->first('password'))->toContain('Harbour Cafe')
        ->and($user->fresh())->not->toBeNull()
        ->and($team->fresh())->not->toBeNull();

    $this->assertAuthenticatedAs($user);
});

it('keeps a shared workspace and what the person made in it, without the person', function () {
    $team = Team::factory()->create();
    $owner = pdpaMember($team, TeamRole::Owner);
    $user = pdpaMember($team, TeamRole::Editor);
    $post = Post::factory()->create(['team_id' => $team->id, 'author_id' => $user->id]);

    $key = ApiKey::query()->create([
        'team_id' => $team->id,
        'created_by' => $user->id,
        'name' => 'CI',
        'livemode' => true,
        'token_prefix' => 'zen_live_abcd',
        'token_last_four' => 'wxyz',
        'token_hash' => ApiKey::hash('zen_live_'.Str::random(40)),
        'scopes' => [ApiScope::PostsRead->value],
    ]);

    app(DeleteAccount::class)->handle($user);

    expect($team->fresh())->not->toBeNull()
        ->and($team->memberships()->pluck('user_id')->all())->toBe([$owner->id])
        ->and($post->fresh())->not->toBeNull()
        ->and($post->fresh()->author_id)->toBeNull()
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($key->fresh()->created_by)->toBeNull();
});

it('removes sign-in identities, notifications, tokens, invitations, reset tokens and exports', function () {
    Storage::fake('local');

    $user = User::factory()->create(['email' => 'ada@example.com']);
    $other = User::factory()->create();

    $identity = new SocialIdentity(['provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'ada@example.com']);
    $identity->user_id = $user->id;
    $identity->save();

    $row = fn (int $userId) => [
        'id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => (new User)->getMorphClass(), 'notifiable_id' => $userId,
        'data' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ];
    DB::table('notifications')->insert([$row($user->id), $row($other->id)]);

    $clientId = (string) Str::uuid();
    DB::table('oauth_access_tokens')->insert([
        ['id' => 'token-of-user', 'user_id' => $user->id, 'client_id' => $clientId, 'scopes' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addDay()],
        ['id' => 'token-of-other', 'user_id' => $other->id, 'client_id' => $clientId, 'scopes' => '[]', 'revoked' => false, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => now()->addDay()],
    ]);
    DB::table('oauth_refresh_tokens')->insert(['id' => 'refresh-of-user', 'access_token_id' => 'token-of-user', 'revoked' => false, 'expires_at' => now()->addDay()]);

    DB::table('password_reset_tokens')->insert(['email' => 'ada@example.com', 'token' => 'hash', 'created_at' => now()]);

    $team = Team::factory()->create();
    $inviter = pdpaMember($team, TeamRole::Owner);
    TeamInvitation::factory()->create(['team_id' => $team->id, 'email' => 'Ada@Example.com', 'invited_by' => $inviter->id]);

    $export = DataExport::query()->create(['user_id' => $user->id, 'status' => DataExport::READY, 'disk' => 'local']);
    $export->forceFill(['path' => 'exports/'.$user->id.'/x.zip', 'expires_at' => now()->addDay()])->save();
    Storage::disk('local')->put($export->path, 'zip');

    EmailSuppression::query()->create(['email' => 'ada@example.com', 'reason' => EmailSuppressionReason::cases()[0], 'source' => EmailSuppression::SOURCE_ADMIN]);

    app(DeleteAccount::class)->handle($user);

    expect(SocialIdentity::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(DB::table('notifications')->pluck('notifiable_id')->all())->toBe([$other->id])
        ->and(DB::table('oauth_access_tokens')->pluck('id')->all())->toBe(['token-of-other'])
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(TeamInvitation::query()->count())->toBe(0)
        ->and(DataExport::query()->count())->toBe(0)
        // Why we never write to that address again: kept.
        ->and(EmailSuppression::query()->where('email', 'ada@example.com')->exists())->toBeTrue();

    Storage::disk('local')->assertMissing('exports/'.$user->id.'/x.zip');
});

it('keeps audit entries but takes the person out of them', function () {
    $team = Team::factory()->create();
    $owner = pdpaMember($team, TeamRole::Owner, ['email' => 'owner@example.com']);
    $user = pdpaMember($team, TeamRole::Editor, ['email' => 'ada@example.com', 'name' => 'Ada Lovelace']);

    // By the person, about the person, and one that only quotes their address.
    $this->actingAs($user)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get(route('profile.edit'));
    $own = Audit::record('post.created', ['post', 'p1'], ['by' => 'Ada Lovelace'], $team, 'A post by Ada Lovelace', $user);
    $about = Audit::record('workspace.member.role_changed', $user, ['email' => 'ada@example.com'], $team, 'ada@example.com', $owner);
    $quoted = Audit::record('workspace.invitation.sent', ['invitation', 'i1'], ['email' => 'ADA@example.com', 'role' => 'editor'], $team, 'ada@example.com', $owner);
    $unrelated = Audit::record('post.created', ['post', 'p2'], ['title' => 'Ada Lovelace Day'], $team, 'Ada Lovelace Day', $owner);

    app(DeleteAccount::class)->handle($user);

    $fresh = fn (AuditLog $entry) => DB::table('audit_logs')->where('id', $entry->id)->first();

    expect($fresh($own)->actor_id)->toBeNull()
        ->and($fresh($own)->ip)->toBeNull()
        ->and($fresh($own)->user_agent)->toBeNull()
        ->and($fresh($own)->summary)->toBe('A post by '.DeleteAccount::PLACEHOLDER)
        ->and($fresh($own)->action)->toBe('post.created')
        ->and($fresh($about)->summary)->toBe(DeleteAccount::PLACEHOLDER)
        ->and(json_decode($fresh($about)->changes, true))->toBe(['email' => DeleteAccount::PLACEHOLDER])
        ->and((int) $fresh($about)->actor_id)->toBe($owner->id)
        ->and(json_decode($fresh($quoted)->changes, true))->toBe(['email' => DeleteAccount::PLACEHOLDER, 'role' => 'editor'])
        // Someone else's entry that merely contains the same words is left alone.
        ->and($fresh($unrelated)->summary)->toBe('Ada Lovelace Day');

    $all = DB::table('audit_logs')->get()->map(fn ($row) => Str::lower($row->summary.' '.$row->changes))->implode(' ');

    expect($all)->not->toContain('ada@example.com');

    $deleted = DB::table('audit_logs')->where('action', 'auth.account.deleted')->first();

    expect($deleted)->not->toBeNull()
        ->and($deleted->actor_id)->toBeNull()
        ->and($deleted->ip)->toBeNull()
        ->and($deleted->changes)->toBeNull();
});

it('lets a co-owned workspace go on without the person', function () {
    $team = Team::factory()->create();
    $user = pdpaMember($team, TeamRole::Owner);
    $coOwner = pdpaMember($team, TeamRole::Owner);

    expect(app(DeleteAccount::class)->blockers($user))->toBeEmpty();

    app(DeleteAccount::class)->handle($user);

    expect($team->fresh())->not->toBeNull()
        ->and($team->memberships()->pluck('user_id')->all())->toBe([$coOwner->id]);
});
