<?php

namespace App\Api\Links;

use App\Api\Problems\Problem;
use App\Connectors\ConnectorCatalog;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Exceptions\ConnectorNotInPlan;
use App\Exceptions\EntitlementException;
use App\Models\Channel;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Connect links (docs/API.md E11): a signed address, good for a short
 * while, that starts connecting a platform to a workspace. Made by the API
 * (`POST /connect_links`) and by MCP (`create_connect_link`).
 *
 * The link names the workspace, the platform and, for a reconnect, the
 * channel: nothing else. It carries no credential and grants nothing. The
 * person who opens it signs in to Zenister as themselves, must be a member
 * of that workspace with the permission to connect channels, and then goes
 * through the same start as "Connect" on the Channels screen
 * (App\Http\Controllers\Api\Hosted\ConnectLinkController, which hands over
 * to App\Actions\Channels\StartConnect).
 *
 * Nothing is stored: the signature and its expiry are the whole link.
 */
final class ConnectLinks
{
    /** Name of the route the link opens (routes/web.php). */
    public const ROUTE = 'connect-links.open';

    public function __construct(
        private ConnectorRegistry $registry,
        private ConnectorCatalog $catalog,
        private Entitlements $entitlements,
    ) {}

    /**
     * How long a link works when the caller does not say, and the bounds
     * of what it may ask for, in minutes.
     *
     * @return array{default: int, min: int, max: int}
     */
    public static function minutes(): array
    {
        return [
            'default' => (int) config('api.connect_links.default_minutes', 30),
            'min' => (int) config('api.connect_links.min_minutes', 5),
            'max' => (int) config('api.connect_links.max_minutes', 1440),
        ];
    }

    /**
     * Whether `$platform` is one Zenister knows.
     */
    public function knows(string $platform): bool
    {
        return $this->registry->has($platform);
    }

    /**
     * What is refused when the link is opened is refused here already, so
     * nobody is handed a link that cannot work: a platform that is
     * switched off or not in the plan, and a new channel the plan has no
     * room for.
     *
     * @param  Channel|null  $reconnect  The channel to reconnect; it keeps its ID and history.
     * @return array{url: string, platform: string, platform_name: string, reconnect: Channel|null, expires_at: CarbonImmutable}
     *
     * @throws Problem connector_disabled
     * @throws EntitlementException connector_not_in_plan, plan_limit_reached
     */
    public function create(Team $team, string $platform, ?Channel $reconnect = null, ?int $minutes = null): array
    {
        $name = $this->catalog->get($platform)->name ?? $platform;

        match ($this->registry->availability($team, $platform)) {
            ConnectorRegistry::UNAVAILABLE => throw new Problem('connector_disabled', Response::HTTP_SERVICE_UNAVAILABLE, "{$name} is not available right now.", [
                'platform' => $platform,
                'capability' => 'connect',
            ]),
            ConnectorRegistry::NOT_IN_PLAN => throw (new ConnectorNotInPlan($platform, $name))->forTeam($team),
            default => null,
        };

        if ($reconnect === null) {
            $this->entitlements->for($team)->ensure(Limit::Channels);
        }

        $bounds = self::minutes();
        $expiresAt = CarbonImmutable::now()->addMinutes(max($bounds['min'], min($bounds['max'], $minutes ?? $bounds['default'])));

        return [
            'url' => URL::temporarySignedRoute(self::ROUTE, $expiresAt, array_filter([
                'platform' => $platform,
                'workspace' => $team->slug,
                'channel' => $reconnect?->id,
            ])),
            'platform' => $platform,
            'platform_name' => $name,
            'reconnect' => $reconnect,
            'expires_at' => $expiresAt,
        ];
    }
}
