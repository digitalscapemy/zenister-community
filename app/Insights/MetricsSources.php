<?php

namespace App\Insights;

use App\Connectors\Bluesky\BlueskyMetrics;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\MetricsSource;
use App\Connectors\Contracts\PostHistorySource;
use App\Connectors\Facebook\FacebookMetrics;
use App\Connectors\GoogleBusiness\GoogleBusinessMetrics;
use App\Connectors\Instagram\InstagramMetrics;
use App\Connectors\LinkedIn\LinkedInMetrics;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Mastodon\MastodonMetrics;
use App\Connectors\Pinterest\PinterestMetrics;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Threads\ThreadsMetrics;
use App\Connectors\TikTok\TikTokMetrics;
use App\Connectors\X\XMetrics;
use App\Connectors\YouTube\YouTubeMetrics;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use Illuminate\Contracts\Container\Container;

/**
 * The metrics source of each platform, and whether a channel can be read
 * right now. The insights counterpart of ConnectorRegistry::publisher().
 *
 * Adding a platform = a `MetricsSource` class in its connector folder and a
 * line here. Telegram, Tumblr and WordPress have none: nothing they expose
 * maps onto the uniform metrics yet.
 */
class MetricsSources
{
    /** The channel is read by the daily sync. */
    public const READY = 'ready';

    /** The platform (or this kind of account) has no numbers to read. */
    public const UNSUPPORTED = 'unsupported';

    /** A superadmin switched insights off for the platform, or the connector is off. */
    public const DISABLED = 'disabled';

    /** Connected without the permissions insights need: reconnect to enable. */
    public const MISSING_SCOPE = 'missing_scope';

    /** The channel itself has to be reconnected before anything can be read. */
    public const RECONNECT = 'reconnect';

    /** No longer connected: its history stays, nothing new is read. */
    public const DISCONNECTED = 'disconnected';

    /** The workspace's plan does not offer the platform: nothing is read, its history stays. */
    public const NOT_IN_PLAN = 'not_in_plan';

    /** @var array<string, class-string<MetricsSource>> */
    public const SOURCES = [
        'facebook' => FacebookMetrics::class,
        'instagram' => InstagramMetrics::class,
        'threads' => ThreadsMetrics::class,
        'tiktok' => TikTokMetrics::class,
        'x' => XMetrics::class,
        'bluesky' => BlueskyMetrics::class,
        'mastodon' => MastodonMetrics::class,
        'pinterest' => PinterestMetrics::class,
        'linkedin' => LinkedInMetrics::class,
        'youtube' => YouTubeMetrics::class,
        'google_business' => GoogleBusinessMetrics::class,
    ];

    /** @var array<string, MetricsSource> */
    private array $resolved = [];

    public function __construct(
        private Container $container,
        private ConnectorCatalog $catalog,
        private ConnectorApps $apps,
        private ConnectorRegistry $registry,
    ) {}

    /**
     * Platforms that have a metrics source at all.
     *
     * @return list<string>
     */
    public function platforms(): array
    {
        return array_keys(self::SOURCES);
    }

    /**
     * Platforms whose source can list every post of an account
     * (App\Connectors\Contracts\PostHistorySource).
     *
     * @return list<string>
     */
    public function historyPlatforms(): array
    {
        return array_values(array_filter(
            $this->platforms(),
            fn (string $platform) => is_subclass_of(self::SOURCES[$platform], PostHistorySource::class),
        ));
    }

    public function has(string $platform): bool
    {
        return isset(self::SOURCES[$platform]);
    }

    /**
     * The platform's source, whatever the admin switches say. For reading
     * the profile (which metrics exist), not for calling the platform.
     */
    public function source(string $platform): ?MetricsSource
    {
        if (! $this->has($platform)) {
            return null;
        }

        return $this->resolved[$platform] ??= $this->container->make(self::SOURCES[$platform]);
    }

    public function profile(string $platform): ?MetricsProfile
    {
        return $this->source($platform)?->metrics();
    }

    /**
     * The source to call for a platform, or null when there is none or a
     * superadmin switched insights off.
     */
    public function enabled(string $platform): ?MetricsSource
    {
        return $this->apps->allows($platform, 'insights') ? $this->source($platform) : null;
    }

    /**
     * Whether a channel can be read: one of the constants above.
     */
    public function availability(Channel $channel): string
    {
        $source = $this->source($channel->platform);

        if ($source === null || ! $source->supportsChannel($channel)) {
            return self::UNSUPPORTED;
        }

        if ($channel->disconnected_at !== null || $channel->status === ChannelStatus::Disconnected) {
            return self::DISCONNECTED;
        }

        if ($this->enabled($channel->platform) === null) {
            return self::DISABLED;
        }

        if (! $this->registry->inPlan($channel->team, $channel->platform)) {
            return self::NOT_IN_PLAN;
        }

        if ($channel->status === ChannelStatus::ReconnectRequired) {
            return self::RECONNECT;
        }

        return $this->missingScopes($channel) === [] ? self::READY : self::MISSING_SCOPE;
    }

    /**
     * Insights permissions the platform did not grant this channel. Empty
     * when the grant is not known (older channels, platforms without
     * scopes): then the platform's own answer decides.
     *
     * @return list<string>
     */
    public function missingScopes(Channel $channel): array
    {
        $granted = $channel->scopes ?? [];
        $needed = $this->catalog->get($channel->platform)?->scopes['insights'] ?? [];

        if ($granted === [] || $needed === []) {
            return [];
        }

        return array_values(array_diff($needed, $granted));
    }
}
