<?php

namespace Tests\Feature\Channels;

use App\Actions\Admin\SaveConnectorApp;
use App\Actions\Billing\AssignPlan;
use App\Connectors\ConnectorApps;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\TokenSet;
use App\Entitlements\Entitlements;
use App\Enums\TeamRole;
use App\Models\Channel;
use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use App\Support\SafeHttp;
use Illuminate\Support\Facades\DB;

/**
 * Shared setup for the channel and connector tests.
 */
trait ConnectsChannels
{
    /** A public address every fake host resolves to unless a test says otherwise. */
    public const PUBLIC_IP = '93.184.216.34';

    /**
     * A user who is a member of a (non personal) workspace with the given
     * role, with that workspace as their current one.
     *
     * @return array{0: User, 1: Team}
     */
    public function workspace(TeamRole $role = TeamRole::Owner): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();

        $team->members()->attach($user, ['role' => $role->value]);
        $user->switchTeam($team);

        return [$user->fresh(), $team];
    }

    /**
     * Save a platform's developer app credentials and switch it on, the way
     * a superadmin does in /admin.
     *
     * @param  array<string, mixed>  $credentials
     * @param  array<string, mixed>  $switches
     */
    public function enableConnector(string $platform, array $credentials = [], array $switches = []): void
    {
        app(SaveConnectorApp::class)->handle($platform, $credentials, ['enabled' => true, ...$switches]);

        app(ConnectorApps::class)->flush();
        app()->forgetScopedInstances();
    }

    /**
     * Put a workspace on a plan with the given entitlements.
     *
     * @param  array<string, mixed>  $entitlements
     */
    public function planFor(Team $team, array $entitlements): void
    {
        app(AssignPlan::class)->handle($team, Plan::factory()->withEntitlements($entitlements)->create());
        app(Entitlements::class)->flush();
    }

    /**
     * Answer DNS for SafeHttp. Hosts not listed resolve to a public address.
     *
     * @param  array<string, list<string>>  $hosts
     */
    public function fakeDns(array $hosts = []): void
    {
        SafeHttp::resolveUsing(fn (string $host) => $hosts[$host] ?? [self::PUBLIC_IP]);
    }

    /**
     * A connected channel with stored (encrypted) tokens.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function channelWithTokens(Team $team, string $platform, TokenSet $tokens, array $attributes = []): Channel
    {
        $channel = Channel::factory()->platform($platform)->create(['team_id' => $team->id, ...$attributes]);

        app(ChannelContexts::class)->store($channel, $tokens, app(ConnectorRegistry::class)->get($platform)->manifest());

        return $channel;
    }

    /**
     * An unsigned JWT that expires at the given time, shaped like Bluesky's.
     */
    public function fakeJwt(int $expiresAt, string $subject = 'did:plc:alice'): string
    {
        $encode = fn (array $part) => rtrim(strtr(base64_encode((string) json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => 'ES256K', 'typ' => 'at+jwt']).'.'.$encode(['sub' => $subject, 'exp' => $expiresAt]).'.signature';
    }

    /**
     * A column exactly as it sits in the database, before any cast.
     */
    public function rawCredential(Channel $channel, string $column): ?string
    {
        return DB::table('channel_credentials')->where('channel_id', $channel->id)->value($column);
    }
}
