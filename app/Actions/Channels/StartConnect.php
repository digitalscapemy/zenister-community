<?php

namespace App\Actions\Channels;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\RegistersInstanceApps;
use App\Connectors\Exceptions\ConnectorDisabled;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectChallenge;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\InstanceApps;
use App\Connectors\Runtime\PendingConnect;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Exceptions\ConnectorNotInPlan;
use App\Exceptions\EntitlementException;
use App\Models\Channel;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Begin connecting (or reconnecting) a channel: check that the workspace
 * may, pick the developer app, and ask the connector what happens next.
 */
class StartConnect
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ConnectorCatalog $catalog,
        private Entitlements $entitlements,
        private ChannelContexts $contexts,
        private InstanceApps $instanceApps,
    ) {}

    /**
     * @param  array<string, mixed>  $input  What the person typed, validated with the connector's `inputRules()`.
     * @param  Channel|null  $reconnect  The channel being reconnected; it keeps its ID and history.
     * @return array{0: ConnectChallenge, 1: PendingConnect, 2: ConnectAttempt}
     *
     * @throws AuthorizationException
     * @throws ConnectorException
     * @throws EntitlementException
     */
    public function handle(Team $team, User $user, string $platform, array $input = [], ?Channel $reconnect = null): array
    {
        Gate::forUser($user)->authorize('workspace', [TeamPermission::ConnectChannels, $team]);

        $this->ensureAllowed($team, $platform, $reconnect);

        $connector = $this->registry->get($platform);
        $redirectUri = self::redirectUri($platform);
        $scopes = $this->registry->scopes($platform);
        $app = null;

        if ($connector instanceof RegistersInstanceApps) {
            $host = $connector->instanceHost($input);
            $app = $this->instanceApps->resolve($connector, $platform, $host, $redirectUri, $scopes);
        }

        $attempt = new ConnectAttempt(
            platform: $platform,
            app: $this->contexts->app($platform, $app),
            redirectUri: $redirectUri,
            state: Str::random(48),
            scopes: $scopes,
            input: $input,
        );

        $challenge = $connector->auth()->start($attempt);

        $pending = new PendingConnect(
            platform: $platform,
            state: $attempt->state,
            teamId: $team->id,
            userId: $user->id,
            expiresAt: CarbonImmutable::now()->addMinutes(PendingConnect::TTL_MINUTES),
            channelId: $reconnect?->id,
            appId: $attempt->app->appId,
            scopes: $scopes,
            pending: $challenge->pending,
            code: $challenge->code,
            details: $challenge->details,
        );

        return [$challenge, $pending, $attempt->withPending($challenge->pending)];
    }

    /**
     * The fixed callback URL registered with every platform.
     */
    public static function redirectUri(string $platform): string
    {
        return url("/connect/{$platform}/callback");
    }

    /**
     * A platform must be switched on by a superadmin and be part of the
     * plan; a NEW channel must also fit the plan's channel limit.
     * Reconnecting an existing channel is always allowed while the
     * platform is on.
     */
    private function ensureAllowed(Team $team, string $platform, ?Channel $reconnect): void
    {
        $name = $this->catalog->get($platform)->name ?? $platform;

        match ($this->registry->availability($team, $platform)) {
            ConnectorRegistry::UNAVAILABLE => throw new ConnectorDisabled($name),
            ConnectorRegistry::NOT_IN_PLAN => throw new ConnectorNotInPlan($platform, $name),
            default => null,
        };

        if ($reconnect === null) {
            $this->entitlements->for($team)->ensure(Limit::Channels);
        }
    }
}
