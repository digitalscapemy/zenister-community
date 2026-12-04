<?php

namespace App\Connectors\X;

use App\Connectors\Exceptions\AppCredentialsError;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\Metrics\MetricsReader;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelMetrics;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\MetricSet;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * X insights (API v2, `tweet.read` and `users.read`): the public counts.
 *
 * Channel: the follower count. Posts: impressions, likes, replies,
 * reposts, quotes and bookmarks. X gives no numbers per day, no reach and
 * no link clicks without the paid analytics tiers: the channel's daily
 * numbers are what its posts gained. Reading posts depends on the API plan
 * of Zenister's own app.
 */
final class XMetrics extends MetricsReader
{
    private const API = 'https://api.x.com/2';

    protected function label(): string
    {
        return 'X';
    }

    public function metrics(): MetricsProfile
    {
        return new MetricsProfile(
            channel: ['followers'],
            post: ['impressions', 'engagement'],
            postBatch: 100,
            postLimit: 100,
            // Reads count against the app's monthly plan: only the last month of posts is refreshed.
            postWindowDays: 30,
            notes: [
                'reach' => 'X does not report reach.',
                'clicks' => 'X does not report link clicks through this API.',
            ],
        );
    }

    public function channelMetrics(ChannelContext $ctx, CarbonImmutable $from, CarbonImmutable $to): ChannelMetrics
    {
        $me = $this->get($ctx, self::API.'/users/me', ['user.fields' => 'public_metrics']);

        return new ChannelMetrics(self::int($me['data']['public_metrics']['followers_count'] ?? null));
    }

    public function postMetrics(ChannelContext $ctx, array $externalIds): array
    {
        $ids = array_values(array_filter($externalIds, fn (string $id) => preg_match('/^\d{1,25}$/', $id) === 1));

        if ($ids === []) {
            return [];
        }

        $posts = $this->get($ctx, self::API.'/tweets', ['ids' => implode(',', $ids), 'tweet.fields' => 'public_metrics']);
        $metrics = [];

        foreach ((array) ($posts['data'] ?? []) as $post) {
            $counts = (array) ($post['public_metrics'] ?? []);

            $metrics[(string) ($post['id'] ?? '')] = MetricSet::of(
                impressions: self::int($counts['impression_count'] ?? null),
                parts: [
                    'likes' => self::int($counts['like_count'] ?? null),
                    'comments' => self::int($counts['reply_count'] ?? null),
                    'shares' => self::sum(self::int($counts['retweet_count'] ?? null), self::int($counts['quote_count'] ?? null)),
                    'saves' => self::int($counts['bookmark_count'] ?? null),
                ],
            );
        }

        return $metrics;
    }

    protected function failure(Response $response): ConnectorException
    {
        $kind = implode(' ', array_filter([$response->json('title'), $response->json('reason'), $response->json('type')], 'is_string'));

        // The API plan of Zenister's own app ran out: not the channel's fault.
        if ($response->status() === 402 || preg_match('/CreditsDepleted|client-not-enrolled|usage-capped|UsageCapExceeded/i', $kind) === 1) {
            return new AppCredentialsError("Zenister's X API plan does not allow reading these numbers right now. An administrator has to look at the X connector.", $response->status());
        }

        return parent::failure($response);
    }
}
