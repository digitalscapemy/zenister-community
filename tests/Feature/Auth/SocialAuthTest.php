<?php

namespace Tests\Feature\Auth;

use App\Enums\TeamRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\SocialIdentity;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SocialAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enable('google');
        $this->enable('github');
    }

    // ── Availability ─────────────────────────────────────────────────────────

    public function test_guest_is_redirected_to_the_provider(): void
    {
        Socialite::fake('google');

        $this->get(route('social.redirect', 'google'))
            ->assertRedirect('https://socialite.fake/google/authorize');
    }

    public function test_real_redirect_carries_client_id_callback_scope_and_state(): void
    {
        $response = $this->get(route('social.redirect', 'github'));

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $location);
        $this->assertSame('github-client-id', $query['client_id']);
        $this->assertSame(url('/auth/github/callback'), $query['redirect_uri']);
        $this->assertSame('user:email', $query['scope']);
        $this->assertNotEmpty($query['state']);
        $this->assertSame($query['state'], session('state'));
    }

    public function test_unknown_provider_is_not_found(): void
    {
        $this->get('/auth/facebook/redirect')->assertNotFound();
        $this->get('/auth/facebook/callback?code=abc')->assertNotFound();
    }

    public function test_disabled_provider_is_not_found(): void
    {
        config(['services.google.enabled' => false]);

        $this->get(route('social.redirect', 'google'))->assertNotFound();
        $this->get(route('social.callback', ['google', 'code' => 'abc']))->assertNotFound();

        $this->actingAs(User::factory()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('social.link', 'google'))
            ->assertNotFound();
    }

    public function test_provider_without_client_id_is_not_found(): void
    {
        config(['services.github.client_id' => null]);

        $this->get(route('social.redirect', 'github'))->assertNotFound();
        $this->get(route('social.callback', ['github', 'code' => 'abc']))->assertNotFound();
    }

    public function test_only_available_providers_are_shared_with_the_frontend(): void
    {
        config(['services.github.enabled' => false]);

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('socialProviders', [['key' => 'google', 'name' => 'Google']]),
        );

        config(['services.google.enabled' => false]);

        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->where('socialProviders', []),
        );
    }

    // ── Callback: sign in ────────────────────────────────────────────────────

    public function test_a_linked_account_logs_in(): void
    {
        $user = User::factory()->create();
        $this->identity($user, 'google', 'g-1');

        // The provider email is irrelevant once the account is linked.
        $this->fake('google', id: 'g-1', email: 'someone-else@example.com');

        $this->visitCallback('google')->assertRedirect(route('plan'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, SocialIdentity::count());
    }

    public function test_the_session_is_regenerated_on_login(): void
    {
        $user = User::factory()->create();
        $this->identity($user, 'google', 'g-1');
        $this->fake('google', id: 'g-1');

        $this->get(route('login'));
        $before = session()->getId();

        $this->visitCallback('google');

        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($before, session()->getId());
    }

    public function test_a_suspended_linked_account_cannot_log_in(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['status' => UserStatus::Suspended])->save();
        $this->identity($user, 'github', 'gh-1');
        $this->fake('github', id: 'gh-1');

        $this->visitCallback('github')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['social' => EnsureAccountIsActive::MESSAGE]);

        $this->assertGuest();
    }

    public function test_a_linked_account_with_two_factor_must_pass_the_challenge(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->create();
        $this->identity($user, 'google', 'g-1');
        $this->fake('google', id: 'g-1');

        $this->visitCallback('google')
            ->assertRedirect(route('two-factor.login'))
            ->assertSessionHas('login.id', $user->id);

        $this->assertGuest();

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])
            ->assertRedirect(route('plan'));

        $this->assertAuthenticatedAs($user);
    }

    // ── Callback: existing user with the same email ──────────────────────────

    public function test_a_verified_provider_email_does_not_open_the_existing_account(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->fake('google', id: 'g-1', email: 'Ada@Example.com', verified: true);

        // Owning the mailbox at Google is not owning the account here.
        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());
        $this->assertSame(1, User::count());
    }

    public function test_the_provider_is_connected_once_the_owner_logs_in_with_their_password(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->fake('google', id: 'g-1', email: 'Ada@Example.com', verified: true);

        $this->visitCallback('google')->assertRedirect(route('login'));

        $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'wrong-password']);

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());

        $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('social_identities', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'g-1',
            'email' => 'ada@example.com',
        ]);
    }

    public function test_a_waiting_link_is_not_given_to_another_account(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        $other = User::factory()->create(['email' => 'grace@example.com']);
        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: true);

        $this->visitCallback('google')->assertRedirect(route('login'));

        $this->post(route('login.store'), ['email' => 'grace@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($other);
        $this->assertSame(0, SocialIdentity::count());
        $this->assertFalse(session()->has(SocialAuthController::PENDING_LINK));
    }

    public function test_a_waiting_link_runs_out(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: true);

        $this->visitCallback('google')->assertRedirect(route('login'));

        $this->travel(SocialAuthController::PENDING_LINK_MINUTES + 1)->minutes();

        $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, SocialIdentity::count());
    }

    public function test_github_primary_verified_email_is_connected_after_logging_in_with_the_linked_provider(): void
    {
        // An account that only signs in with Google, and now tries GitHub with the same address.
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => null]);
        $this->identity($user, 'google', 'g-1', 'ada@example.com');

        $this->fake('github', id: 'gh-1', email: 'ada@example.com');
        $this->visitCallback('github')->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertDatabaseMissing('social_identities', ['provider' => 'github']);

        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: true);
        $this->get(route('social.redirect', 'google'));
        $this->visitCallback('google');

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('social_identities', ['user_id' => $user->id, 'provider' => 'github', 'provider_user_id' => 'gh-1']);
    }

    public function test_an_unverified_provider_email_never_links_to_an_existing_user(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: false);

        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'social' => 'An account with this email address already exists. Log in with your password, then connect Google from Settings, Security.',
            ]);

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());
        $this->assertSame(0, $user->socialIdentities()->count());
    }

    public function test_a_verified_provider_email_does_not_link_to_a_user_who_never_confirmed_that_email(): void
    {
        // Someone may have registered this address without owning it.
        User::factory()->unverified()->create(['email' => 'ada@example.com']);
        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: true);

        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());
    }

    public function test_a_suspended_user_is_not_linked_or_logged_in_by_email(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $user->forceFill(['status' => UserStatus::Suspended])->save();
        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: true);

        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['social' => EnsureAccountIsActive::MESSAGE]);

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());
    }

    public function test_an_email_match_with_two_factor_is_linked_only_after_the_challenge(): void
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->withTwoFactor()->create(['email' => 'ada@example.com']);
        $this->fake('google', id: 'g-1', email: 'ada@example.com', verified: true);

        $this->visitCallback('google')->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());

        $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'password'])
            ->assertRedirect(route('two-factor.login'));

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'wrong-code']);

        $this->assertGuest();
        $this->assertSame(0, SocialIdentity::count());

        $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('social_identities', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'g-1',
        ]);
    }

    public function test_a_second_account_of_the_same_provider_is_not_linked_by_email(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->identity($user, 'google', 'g-original');
        $this->fake('google', id: 'g-other', email: 'ada@example.com', verified: true);

        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
        $this->assertSame(1, SocialIdentity::count());
    }

    // ── Callback: new user ───────────────────────────────────────────────────

    public function test_a_new_user_is_created_with_a_personal_workspace(): void
    {
        Event::fake([Registered::class]);

        $this->fake('google', id: 'g-1', email: 'New.Person@Example.com', name: 'New Person', verified: true);

        $response = $this->visitCallback('google');

        $user = User::query()->where('email', 'new.person@example.com')->firstOrFail();

        $response->assertRedirect(route('plan'));
        $this->assertAuthenticatedAs($user);

        $this->assertSame('New Person', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->password);
        $this->assertFalse($user->hasPassword());

        $team = $user->personalTeam();
        $this->assertNotNull($team);
        $this->assertSame("New Person's Workspace", $team->name);
        $this->assertTrue($team->is_personal);
        $this->assertSame($team->id, $user->current_team_id);
        $this->assertSame(TeamRole::Owner, $user->teamRole($team));

        $this->assertDatabaseHas('social_identities', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'g-1',
            'email' => 'new.person@example.com',
        ]);

        Event::assertDispatched(Registered::class);
    }

    public function test_a_new_user_cannot_log_in_with_any_password(): void
    {
        $this->fake('github', id: 'gh-1', email: 'new@example.com', name: null, nickname: 'newbie');
        $this->visitCallback('github');

        $this->assertSame('newbie', User::query()->where('email', 'new@example.com')->value('name'));

        $this->post(route('logout'));
        $this->assertGuest();

        foreach (['', 'password', 'null'] as $password) {
            $this->post(route('login.store'), ['email' => 'new@example.com', 'password' => $password]);
            $this->assertGuest();
        }
    }

    public function test_no_account_is_opened_on_an_unverified_provider_email(): void
    {
        $this->fake('google', id: 'g-1', email: 'new@example.com', verified: false);

        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_github_without_a_verified_primary_email_is_refused(): void
    {
        // Socialite returns no email when GitHub has no primary verified address.
        $this->fake('github', id: 'gh-1', email: null);

        $this->visitCallback('github')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors([
                'social' => 'Your GitHub account has no verified primary email address. Add one on GitHub, or sign up with your email and a password.',
            ]);

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    // ── Callback: workspace invitation ───────────────────────────────────────

    public function test_a_pending_invitation_is_waiting_for_a_user_who_signs_up_with_a_provider(): void
    {
        $owner = User::factory()->create();
        // The default plan seats one person; this workspace has room for the guest.
        $team = Team::factory()->create(['name' => 'Acme', 'limit_overrides' => ['members.max' => ['value' => 5]]]);
        $team->members()->attach($owner, ['role' => TeamRole::Owner->value]);

        $invitation = TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => 'invited@example.com',
            'role' => TeamRole::Editor,
            'invited_by' => $owner->id,
        ]);

        Socialite::fake('google', $this->socialiteUser('g-1', 'invited@example.com', verified: true));

        $this->get(route('social.redirect', ['google', 'invitation' => $invitation->plainCode]))
            ->assertSessionHas(SocialAuthController::INVITATION, $invitation->plainCode);

        $this->visitCallback('google');

        $user = User::query()->where('email', 'invited@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);

        // Same as registering with a password: the invitation is offered on Plan…
        $this->get(route('plan'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('plan')
                ->where('pendingInvitations.0.id', $invitation->id)
                ->where('pendingInvitations.0.team.name', 'Acme'),
            );

        // …and can be accepted.
        $this->post(route('invitations.accept', $invitation));

        $this->assertSame(TeamRole::Editor, $user->fresh()->teamRole($team));
    }

    public function test_a_failed_sign_in_returns_to_login_with_the_invitation(): void
    {
        $this->fake('google', id: 'g-1', email: 'new@example.com', verified: false);

        $this->withSession([SocialAuthController::INVITATION => 'invite-code'])
            ->visitCallback('google')
            ->assertRedirect(route('login', ['invitation' => 'invite-code']))
            ->assertSessionHasErrors('social');
    }

    // ── Callback: provider errors ────────────────────────────────────────────

    public function test_denied_consent_returns_to_login_with_a_message(): void
    {
        Socialite::fake('google', fn () => $this->fail('The provider must not be asked for a user.'));

        $this->get(route('social.callback', ['google', 'error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
    }

    public function test_a_state_mismatch_is_refused(): void
    {
        Socialite::fake('google', fn () => throw new InvalidStateException);

        $this->visitCallback('google')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_the_real_driver_rejects_a_callback_without_a_matching_state(): void
    {
        // No fake: Socialite's own state check runs before any request to the provider.
        $this->withSession(['state' => 'expected-state'])
            ->get(route('social.callback', ['google', 'code' => 'abc', 'state' => 'forged-state']))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
    }

    public function test_a_provider_failure_returns_to_login_with_a_message(): void
    {
        Socialite::fake('github', fn () => throw new RuntimeException('GitHub is down'));

        $this->visitCallback('github')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('social');

        $this->assertGuest();
    }

    // ── Connect from settings ────────────────────────────────────────────────

    public function test_connect_starts_with_a_post_and_goes_to_the_provider(): void
    {
        Socialite::fake('google');
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('social.link', 'google'))
            ->assertRedirect('https://socialite.fake/google/authorize')
            ->assertSessionHas(SocialAuthController::LINK_INTENT, ['provider' => 'google', 'user_id' => $user->id]);
    }

    public function test_connect_requires_a_confirmed_password(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('social.link', 'google'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_signed_in_users_cannot_use_the_guest_redirect(): void
    {
        Socialite::fake('google');

        $this->actingAs(User::factory()->create())
            ->get(route('social.redirect', 'google'))
            ->assertRedirect()
            ->assertSessionMissing(SocialAuthController::LINK_INTENT);
    }

    public function test_a_signed_in_user_links_the_provider_account(): void
    {
        $user = User::factory()->create(['email' => 'me@example.com']);

        // A different, unverified provider email is fine: the user is signed in and chose to connect.
        $this->fake('google', id: 'g-1', email: 'other@example.com', verified: false);

        $this->actingAs($user)
            ->withSession([SocialAuthController::LINK_INTENT => ['provider' => 'google', 'user_id' => $user->id]])
            ->visitCallback('google')
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas(SocialAuthController::STATUS.'.type', 'success');

        $this->assertDatabaseHas('social_identities', [
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'g-1',
            'email' => 'other@example.com',
        ]);
        $this->assertSame(1, User::count());
    }

    public function test_linking_is_refused_when_the_provider_account_belongs_to_someone_else(): void
    {
        $other = User::factory()->create();
        $this->identity($other, 'google', 'g-1');

        $user = User::factory()->create();
        $this->fake('google', id: 'g-1');

        $this->actingAs($user)
            ->withSession([SocialAuthController::LINK_INTENT => ['provider' => 'google', 'user_id' => $user->id]])
            ->visitCallback('google')
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas(SocialAuthController::STATUS.'.type', 'error');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, $user->socialIdentities()->count());
        $this->assertSame($other->id, SocialIdentity::query()->sole()->user_id);
    }

    public function test_a_signed_in_user_who_did_not_ask_to_connect_is_left_unchanged(): void
    {
        $other = User::factory()->create();
        $this->identity($other, 'google', 'g-1');

        $user = User::factory()->create();
        Socialite::fake('google', fn () => $this->fail('The provider must not be asked for a user.'));

        // No link intent in the session, or one made for another account or provider.
        foreach ([[], ['provider' => 'google', 'user_id' => $other->id], ['provider' => 'github', 'user_id' => $user->id]] as $intent) {
            $this->actingAs($user)
                ->withSession([SocialAuthController::LINK_INTENT => $intent])
                ->visitCallback('google')
                ->assertRedirect(route('plan.current'));

            $this->assertAuthenticatedAs($user);
            $this->assertSame(0, $user->socialIdentities()->count());
        }
    }

    public function test_a_cancelled_connect_returns_to_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession([SocialAuthController::LINK_INTENT => ['provider' => 'github', 'user_id' => $user->id]])
            ->get(route('social.callback', ['github', 'error' => 'access_denied']))
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas(SocialAuthController::STATUS.'.type', 'error');

        $this->assertSame(0, SocialIdentity::count());
    }

    // ── Disconnect ───────────────────────────────────────────────────────────

    public function test_a_provider_can_be_disconnected_when_a_password_is_set(): void
    {
        $user = User::factory()->create();
        $this->identity($user, 'google', 'g-1');

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('security.edit'))
            ->delete(route('social.unlink', 'google'))
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas(SocialAuthController::STATUS.'.type', 'success');

        $this->assertSame(0, SocialIdentity::count());
    }

    public function test_the_last_way_to_log_in_cannot_be_disconnected(): void
    {
        $user = $this->socialOnlyUser();
        $this->identity($user, 'google', 'g-1');

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->delete(route('social.unlink', 'google'))
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas(SocialAuthController::STATUS.'.type', 'error');

        $this->assertSame(1, $user->socialIdentities()->count());
    }

    public function test_a_provider_can_be_disconnected_when_another_one_is_linked(): void
    {
        $user = $this->socialOnlyUser();
        $this->identity($user, 'google', 'g-1');
        $this->identity($user, 'github', 'gh-1');

        $this->actingAs($user)->delete(route('social.unlink', 'google'));

        $this->assertSame(['github'], $user->socialIdentities()->pluck('provider')->map->value->all());

        // GitHub is now the last one.
        $this->actingAs($user)->delete(route('social.unlink', 'github'));

        $this->assertSame(1, $user->socialIdentities()->count());
    }

    public function test_a_provider_can_be_disconnected_when_a_passkey_exists(): void
    {
        $this->skipUnlessFortifyHas(Features::passkeys());

        $user = $this->socialOnlyUser();
        $this->identity($user, 'github', 'gh-1');

        $user->passkeys()->forceCreate([
            'user_id' => $user->id,
            'name' => 'Laptop',
            'credential_id' => 'credential-1',
            'credential' => [],
        ]);

        $this->actingAs($user)->delete(route('social.unlink', 'github'));

        $this->assertSame(0, $user->socialIdentities()->count());
    }

    public function test_a_switched_off_provider_can_still_be_disconnected(): void
    {
        $user = User::factory()->create();
        $this->identity($user, 'google', 'g-1');

        config(['services.google.enabled' => false]);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('social.unlink', 'google'));

        $this->assertSame(0, SocialIdentity::count());
    }

    public function test_users_only_disconnect_their_own_accounts(): void
    {
        $other = User::factory()->create();
        $this->identity($other, 'google', 'g-1');

        $this->actingAs(User::factory()->create())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('social.unlink', 'google'));

        $this->assertSame(1, $other->socialIdentities()->count());
    }

    // ── Settings for accounts without a password ─────────────────────────────

    public function test_security_page_lists_connected_accounts(): void
    {
        $user = User::factory()->create();
        $this->identity($user, 'google', 'g-1', 'me@gmail.com');

        config(['services.github.enabled' => false]);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('hasPassword', true)
                ->where('connectedAccounts.canDisconnect', true)
                ->where('connectedAccounts.providers', [
                    ['key' => 'google', 'name' => 'Google', 'available' => true, 'connected' => true, 'email' => 'me@gmail.com'],
                ]),
            );
    }

    public function test_an_account_without_a_password_opens_security_settings_without_confirming_one(): void
    {
        $user = $this->socialOnlyUser();
        $this->identity($user, 'google', 'g-1');

        $this->actingAs($user)
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('hasPassword', false)
                ->where('connectedAccounts.canDisconnect', false),
            );
    }

    public function test_an_account_without_a_password_can_set_one_without_a_current_password(): void
    {
        $user = $this->socialOnlyUser();
        $this->identity($user, 'google', 'g-1');

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'));

        $user->refresh();

        $this->assertTrue($user->hasPassword());
        $this->assertTrue(Hash::check('new-password', $user->password));

        // With a password set, the provider is no longer the last way in.
        $this->actingAs($user)->delete(route('social.unlink', 'google'));

        $this->assertSame(0, $user->socialIdentities()->count());
    }

    public function test_an_account_with_a_password_still_needs_the_current_one_to_change_it(): void
    {
        $user = User::factory()->create();
        $this->identity($user, 'google', 'g-1');

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('password', $user->refresh()->password));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function enable(string $provider): void
    {
        config([
            "services.{$provider}.enabled" => true,
            "services.{$provider}.client_id" => "{$provider}-client-id",
            "services.{$provider}.client_secret" => "{$provider}-client-secret",
            "services.{$provider}.redirect" => "/auth/{$provider}/callback",
        ]);
    }

    private function fake(
        string $provider,
        string $id,
        ?string $email = 'person@example.com',
        ?string $name = 'Some Person',
        ?string $nickname = null,
        bool $verified = true,
    ): void {
        Socialite::fake($provider, $this->socialiteUser($id, $email, $name, $nickname, $verified));
    }

    private function socialiteUser(
        string $id,
        ?string $email,
        ?string $name = 'Some Person',
        ?string $nickname = null,
        bool $verified = true,
    ): SocialiteUser {
        return (new SocialiteUser)
            ->setRaw(['sub' => $id, 'email' => $email, 'email_verified' => $verified])
            ->map([
                'id' => $id,
                'name' => $name,
                'nickname' => $nickname,
                'email' => $email,
                'avatar' => 'https://example.com/avatar.png',
            ]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function visitCallback(string $provider)
    {
        return $this->get(route('social.callback', [$provider, 'code' => 'code', 'state' => 'state']));
    }

    private function identity(User $user, string $provider, string $id, ?string $email = null): SocialIdentity
    {
        return $user->socialIdentities()->create([
            'provider' => $provider,
            'provider_user_id' => $id,
            'email' => $email,
        ]);
    }

    private function socialOnlyUser(): User
    {
        return User::factory()->create(['password' => null]);
    }
}
