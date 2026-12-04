<?php

namespace App\Connectors\Runtime;

use App\Connectors\Bluesky\BlueskyConnector;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Facebook\FacebookConnector;
use App\Connectors\GoogleBusiness\GoogleBusinessConnector;
use App\Connectors\Instagram\InstagramConnector;
use App\Connectors\LinkedIn\LinkedInConnector;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Mastodon\MastodonConnector;
use App\Connectors\Pinterest\PinterestConnector;
use App\Connectors\Telegram\TelegramConnector;
use App\Connectors\Threads\ThreadsConnector;
use App\Connectors\TikTok\TikTokConnector;
use App\Connectors\Tumblr\TumblrConnector;
use App\Connectors\WordPress\WordPressConnector;
use App\Connectors\X\XConnector;
use App\Connectors\YouTube\YouTubeConnector;
use App\Entitlements\Entitlements;
use App\Models\Team;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * The 14 connectors by platform, and whether a workspace may use each.
 * See docs/ARCHITECTURE.md section 4.3.
 *
 * Adding a platform = a catalog entry, a connector class, a line here.
 */
class ConnectorRegistry
{
    /** A superadmin has it switched on and the plan includes it. */
    public const AVAILABLE = 'available';

    /** Switched off or not set up in /admin. */
    public const UNAVAILABLE = 'unavailable';

    /** Switched on, but not part of the workspace's plan. */
    public const NOT_IN_PLAN = 'not_in_plan';

    /** @var array<string, class-string<Connector>> */
    public const CONNECTORS = [
        'facebook' => FacebookConnector::class,
        'instagram' => InstagramConnector::class,
        'threads' => ThreadsConnector::class,
        'tiktok' => TikTokConnector::class,
        'x' => XConnector::class,
        'bluesky' => BlueskyConnector::class,
        'mastodon' => MastodonConnector::class,
        'telegram' => TelegramConnector::class,
        'pinterest' => PinterestConnector::class,
        'linkedin' => LinkedInConnector::class,
        'youtube' => YouTubeConnector::class,
        'google_business' => GoogleBusinessConnector::class,
        'tumblr' => TumblrConnector::class,
        'wordpress' => WordPressConnector::class,
    ];

    /** @var array<string, Connector> */
    private array $resolved = [];

    public function __construct(
        private Container $container,
        private ConnectorCatalog $catalog,
        private ConnectorApps $apps,
        private Entitlements $entitlements,
    ) {}

    /**
     * @return list<string>
     */
    public function platforms(): array
    {
        return array_keys(self::CONNECTORS);
    }

    public function has(string $platform): bool
    {
        return isset(self::CONNECTORS[$platform]) && $this->catalog->get($platform) !== null;
    }

    public function get(string $platform): Connector
    {
        if (! $this->has($platform)) {
            throw new InvalidArgumentException("Unknown connector platform [{$platform}].");
        }

        return $this->resolved[$platform] ??= $this->container->make(self::CONNECTORS[$platform]);
    }

    /**
     * The platform's publisher, or null when the connector cannot publish
     * yet or a superadmin switched publishing off. The engine treats null
     * as `connector_disabled` and holds the post.
     */
    public function publisher(string $platform): ?Publisher
    {
        if (! $this->has($platform) || ! $this->apps->allows($platform, 'publish')) {
            return null;
        }

        $connector = $this->get($platform);

        return $connector instanceof Publisher ? $connector : null;
    }

    /**
     * @return array<string, Manifest>
     */
    public function manifests(): array
    {
        $manifests = [];

        foreach ($this->platforms() as $platform) {
            $manifests[$platform] = $this->get($platform)->manifest();
        }

        return $manifests;
    }

    /**
     * Whether a workspace may connect to a platform: AVAILABLE,
     * UNAVAILABLE or NOT_IN_PLAN.
     */
    public function availability(Team $team, string $platform): string
    {
        if (! $this->has($platform) || ! $this->apps->isEnabled($platform)) {
            return self::UNAVAILABLE;
        }

        return $this->entitlements->for($team)->allowsConnector($platform) ? self::AVAILABLE : self::NOT_IN_PLAN;
    }

    /**
     * Whether the workspace's plan (still) offers the platform. Asked for
     * channels that are already connected: when the answer is no, the
     * engine holds their posts (HoldReason::ConnectorNotInPlan) and the
     * Inbox and Insights syncs leave them alone.
     */
    public function inPlan(Team $team, string $platform): bool
    {
        return ! $this->entitlements->for($team)->excludesConnector($platform);
    }

    /**
     * Platforms a workspace can connect to right now.
     *
     * @return list<string>
     */
    public function enabledFor(Team $team): array
    {
        return array_values(array_filter(
            $this->platforms(),
            fn (string $platform) => $this->availability($team, $platform) === self::AVAILABLE,
        ));
    }

    /**
     * Scopes to ask for when connecting: those of every capability the
     * superadmin has switched on for the platform.
     *
     * @return list<string>
     */
    public function scopes(string $platform): array
    {
        $definition = $this->catalog->get($platform);
        $connector = $this->apps->connector($platform);
        $scopes = [];

        foreach ($definition->scopes ?? [] as $capability => $list) {
            if ($definition?->supports($capability) && $connector->getAttribute("{$capability}_enabled")) {
                $scopes = [...$scopes, ...$list];
            }
        }

        return array_values(array_unique($scopes));
    }

    /**
     * Scopes without which a channel cannot publish.
     *
     * @return list<string>
     */
    public function requiredScopes(string $platform): array
    {
        $definition = $this->catalog->get($platform);

        return array_values(array_diff($definition->scopes['publish'] ?? [], $definition->optionalScopes ?? []));
    }
}
