<?php

namespace Tests\Feature\Insights;

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\TokenSet;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\PostTargetStatus;
use App\Insights\InsightsHistory;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;

/**
 * Shared setup for the insights tests: a workspace whose plan has
 * insights, connected channels with tokens, published posts and stored
 * snapshots.
 */
trait SeedsInsights
{
    use ConnectsChannels;

    /** App credentials that satisfy every platform's catalog entry. */
    public const APP = [
        'app_id' => 'app-1', 'app_secret' => 'secret-0123456789',
        'client_id' => 'client-1', 'client_secret' => 'secret-0123456789',
        'client_key' => 'key-1',
    ];

    /**
     * Put the workspace on a plan with (or without) insights, showing
     * `$historyDays` days back (null = unlimited).
     */
    public function insightsPlan(Team $team, bool $insights = true, ?int $historyDays = 365): void
    {
        $this->planFor($team, [
            Feature::Insights->value => $insights,
            Limit::InsightsHistoryDays->value => $historyDays,
            TeamEntitlements::CONNECTORS => '*',
        ]);

        app(InsightsHistory::class)->flush();
    }

    /**
     * A connected channel of a platform that is switched on, with a token.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function insightsChannel(Team $team, string $platform, array $attributes = []): Channel
    {
        $this->enableConnector($platform, self::APP);

        return $this->channelWithTokens($team, $platform, new TokenSet('token-1'), $attributes);
    }

    /**
     * A post target that went out on the channel.
     */
    public function publishedTarget(Channel $channel, string $externalId, CarbonImmutable|string $publishedAt, string $body = 'A post', bool $livemode = true): PostTarget
    {
        $post = Post::factory()->create(['team_id' => $channel->team_id, 'body' => $body]);
        $post->forceFill(['livemode' => $livemode])->save();

        $target = PostTarget::factory()->for($post)->for($channel)->create();

        $target->forceFill([
            'status' => PostTargetStatus::Published,
            'external_id' => $externalId,
            'external_url' => "https://example.test/{$externalId}",
            'published_at' => CarbonImmutable::parse($publishedAt),
        ])->save();

        return $target;
    }

    /**
     * Store a channel day as the sync would.
     *
     * @param  array<string, int|null>  $values
     */
    public function channelDay(Channel $channel, string $day, array $values): void
    {
        DB::table('channel_metrics_daily')->insert([
            'channel_id' => $channel->id, 'day' => $day, 'team_id' => $channel->team_id, 'platform' => $channel->platform,
            'followers' => null, 'impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null,
            'breakdown' => null, 'is_final' => true, 'synced_at' => now(),
            ...$values,
        ]);
    }

    /**
     * Give a published target its newest numbers.
     *
     * @param  array<string, int|null>  $metrics
     */
    public function latestMetrics(PostTarget $target, array $metrics): void
    {
        DB::table('post_targets')->where('id', $target->id)->update([
            'metrics_latest' => json_encode(['impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null, 'video_views' => null, 'breakdown' => [], ...$metrics]),
            'metrics_synced_at' => now(),
        ]);
    }

    /**
     * The stored row of a channel day, or null.
     */
    public function storedDay(Channel $channel, string $day): ?object
    {
        return DB::table('channel_metrics_daily')->where('channel_id', $channel->id)->where('day', $day)->first();
    }

    /**
     * Forget every faked answer, so the next `Http::fake()` is the one that
     * answers (the first matching fake wins otherwise).
     */
    public function resetHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    public function contextOf(Channel $channel): ChannelContext
    {
        return app(ChannelContexts::class)->for($channel->fresh());
    }
}
