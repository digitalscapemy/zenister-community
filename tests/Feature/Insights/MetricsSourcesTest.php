<?php

use App\Connectors\Contracts\MetricsSource;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Exceptions\RateLimited;
use App\Connectors\Manifest\MetricsProfile;
use App\Connectors\OAuth\MetaGraph;
use App\Connectors\Runtime\TokenSet;
use App\Insights\MetricsSources;
use App\Models\ConnectorApp;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

/*
| Each platform's MetricsSource against a faked platform: which calls it
| makes, how the answer maps onto the uniform metrics, and that a number
| the platform does not report stays null.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    $this->fakeDns();
    [$this->user, $this->team] = $this->workspace();
    $this->from = CarbonImmutable::parse('2026-11-23', 'Asia/Kuala_Lumpur');
    $this->to = CarbonImmutable::parse('2026-11-24', 'Asia/Kuala_Lumpur');
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function metricsOf(string $platform): MetricsSource
{
    return app(MetricsSources::class)->source($platform);
}

/** The requests sent to addresses containing `$part`. */
function sentTo(string $part): array
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), $part))->map(fn (array $pair) => $pair[0])->values()->all();
}

it('has a source for eleven platforms and none for the three without numbers', function () {
    $sources = app(MetricsSources::class);

    expect($sources->platforms())->toBe(['facebook', 'instagram', 'threads', 'tiktok', 'x', 'bluesky', 'mastodon', 'pinterest', 'linkedin', 'youtube', 'google_business'])
        ->and($sources->source('telegram'))->toBeNull()
        ->and($sources->source('tumblr'))->toBeNull()
        ->and($sources->source('wordpress'))->toBeNull();

    foreach ($sources->platforms() as $platform) {
        $profile = $sources->profile($platform);

        // Only uniform metrics are declared, and a profile never claims a history it cannot page through.
        expect(array_diff($profile->channel, MetricsProfile::UNIFORM))->toBe([])
            ->and(array_diff($profile->post, [...MetricsProfile::FLOWS, MetricsProfile::VIDEO_VIEWS]))->toBe([])
            ->and($profile->maxRangeDays)->toBeGreaterThan(0)
            ->and($profile->postBatch)->toBeGreaterThan(0);
    }
});

it('reads Facebook Page insights and post numbers', function () {
    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);

    Http::fake([
        'graph.facebook.com/*/1001/insights*' => Http::response(['data' => [
            ['name' => 'page_media_view', 'period' => 'day', 'values' => [
                ['value' => 120, 'end_time' => '2026-11-24T08:00:00+0000'],
                ['value' => 80, 'end_time' => '2026-11-25T08:00:00+0000'],
                ['value' => 5, 'end_time' => '2026-11-26T08:00:00+0000'],
            ]],
            ['name' => 'page_total_media_view_unique', 'period' => 'day', 'values' => [['value' => 90, 'end_time' => '2026-11-24T08:00:00+0000']]],
            ['name' => 'page_post_engagements', 'period' => 'day', 'values' => [['value' => 14, 'end_time' => '2026-11-24T08:00:00+0000']]],
        ]]),
        'graph.facebook.com/*/1001?*' => Http::response(['followers_count' => 2500, 'fan_count' => 2400, 'id' => '1001']),
        'graph.facebook.com/*/1001_1?*' => Http::response([
            'id' => '1001_1', 'shares' => ['count' => 3],
            'reactions' => ['summary' => ['total_count' => 20]], 'comments' => ['summary' => ['total_count' => 4]],
            'insights' => ['data' => [
                ['name' => 'post_media_view', 'values' => [['value' => 900]]],
                ['name' => 'post_total_media_view_unique', 'values' => [['value' => 700]]],
                ['name' => 'post_clicks', 'values' => [['value' => 31]]],
            ]],
        ]),
        'graph.facebook.com/*/1001_gone?*' => Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100, 'error_subcode' => 33]], 400),
    ]);

    $metrics = metricsOf('facebook')->channelMetrics($this->contextOf($channel), $this->from, $this->to);

    expect($metrics->followers)->toBe(2500)
        // A value is stamped with the end of its day; the day after the range is dropped.
        ->and(array_keys($metrics->days))->toBe(['2026-11-23', '2026-11-24'])
        ->and($metrics->days['2026-11-23']->impressions)->toBe(120)
        ->and($metrics->days['2026-11-23']->reach)->toBe(90)
        ->and($metrics->days['2026-11-23']->engagement)->toBe(14)
        ->and($metrics->days['2026-11-23']->clicks)->toBeNull()
        ->and($metrics->days['2026-11-24']->reach)->toBeNull();

    $posts = metricsOf('facebook')->postMetrics($this->contextOf($channel), ['1001_1', '1001_gone']);

    expect(array_keys($posts))->toBe(['1001_1'])
        ->and($posts['1001_1']->impressions)->toBe(900)
        ->and($posts['1001_1']->reach)->toBe(700)
        ->and($posts['1001_1']->clicks)->toBe(31)
        ->and($posts['1001_1']->engagement)->toBe(27)
        ->and($posts['1001_1']->breakdown)->toBe(['likes' => 20, 'comments' => 4, 'shares' => 3]);

    // The token travels in the header, with the app secret proof, never in the address.
    $request = sentTo('/insights')[0];

    expect($request->header('Authorization'))->toBe(['Bearer token-1'])
        ->and($request->url())->toContain('appsecret_proof=')->not->toContain('token-1');
});

it('still reads Facebook post engagement when Meta answers the post insights with a 500', function () {
    $channel = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001', 'kind' => 'page']);

    Http::fake(function (Request $request) {
        if (str_contains(urldecode($request->url()), 'insights.metric(')) {
            return Http::response(['error' => ['message' => 'An unexpected error has occurred.', 'code' => 100]], 500);
        }

        return Http::response([
            'id' => '1001_1', 'shares' => ['count' => 1],
            'reactions' => ['summary' => ['total_count' => 5]], 'comments' => ['summary' => ['total_count' => 2]],
        ]);
    });

    $posts = metricsOf('facebook')->postMetrics($this->contextOf($channel), ['1001_1']);

    expect($posts['1001_1']->engagement)->toBe(8)
        ->and($posts['1001_1']->impressions)->toBeNull()
        ->and($posts['1001_1']->clicks)->toBeNull();
});

it('names what Meta said when it answers with a 500', function () {
    $e = MetaGraph::failure('Facebook', new Illuminate\Http\Client\Response(
        new Response(500, [], json_encode(['error' => ['message' => 'Unknown thing', 'code' => 100]])),
    ));

    expect($e->getMessage())->toBe('Facebook is having problems (HTTP 500: Unknown thing (code 100)). Try again in a moment.');
});

it('reads Instagram reach as a series and the other totals day by day', function () {
    $channel = $this->insightsChannel($this->team, 'instagram', ['external_id' => '1784']);

    Http::fake(function (Request $request) {
        $url = urldecode($request->url());

        return match (true) {
            str_contains($url, '/me?') => Http::response(['followers_count' => 810]),
            str_contains($url, 'metric_type=total_value') => Http::response(['data' => [
                ['name' => 'views', 'total_value' => ['value' => 300]],
                ['name' => 'total_interactions', 'total_value' => ['value' => 25]],
                ['name' => 'profile_links_taps', 'total_value' => ['value' => 2]],
            ]]),
            str_contains($url, '/1784/insights') => Http::response(['data' => [['name' => 'reach', 'values' => [
                ['value' => 150, 'end_time' => '2026-11-24T08:00:00+0000'],
            ]]]]),
            str_contains($url, '/media-1/insights') => Http::response(['data' => [
                ['name' => 'views', 'values' => [['value' => 500]]],
                ['name' => 'reach', 'values' => [['value' => 420]]],
                ['name' => 'likes', 'values' => [['value' => 30]]],
                ['name' => 'comments', 'values' => [['value' => 5]]],
                ['name' => 'saved', 'values' => [['value' => 2]]],
                ['name' => 'total_interactions', 'values' => [['value' => 40]]],
            ]]),
            default => Http::response(['error' => ['message' => 'Unexpected', 'code' => 100]], 400),
        };
    });

    $metrics = metricsOf('instagram')->channelMetrics($this->contextOf($channel), $this->from, $this->to);

    expect($metrics->followers)->toBe(810)
        ->and($metrics->days['2026-11-23']->reach)->toBe(150)
        ->and($metrics->days['2026-11-23']->impressions)->toBe(300)
        ->and($metrics->days['2026-11-23']->engagement)->toBe(25)
        ->and($metrics->days['2026-11-23']->clicks)->toBe(2)
        ->and($metrics->days['2026-11-24']->reach)->toBeNull()
        // One totals call per day of the range.
        ->and(count(array_filter(sentTo('/1784/insights'), fn (Request $request) => str_contains($request->url(), 'total_value'))))->toBe(2);

    $post = metricsOf('instagram')->postMetrics($this->contextOf($channel), ['media-1'])['media-1'];

    expect($post->impressions)->toBe(500)
        ->and($post->reach)->toBe(420)
        // Instagram's own total wins over the sum of the parts.
        ->and($post->engagement)->toBe(40)
        ->and($post->clicks)->toBeNull()
        ->and($post->breakdown)->toBe(['likes' => 30, 'comments' => 5, 'saves' => 2]);
});

it('reads Threads views per day and post numbers', function () {
    $channel = $this->insightsChannel($this->team, 'threads', ['external_id' => '555']);

    Http::fake([
        'graph.threads.net/*/555/threads_insights*' => Http::response(['data' => [
            ['name' => 'views', 'values' => [['value' => 70, 'end_time' => '2026-11-24T08:00:00+0000']]],
            ['name' => 'followers_count', 'total_value' => ['value' => 321]],
        ]]),
        'graph.threads.net/*/t-1/insights*' => Http::response(['data' => [
            ['name' => 'views', 'values' => [['value' => 40]]],
            ['name' => 'likes', 'values' => [['value' => 6]]],
            ['name' => 'replies', 'values' => [['value' => 1]]],
            ['name' => 'reposts', 'values' => [['value' => 2]]],
            ['name' => 'quotes', 'values' => [['value' => 1]]],
        ]]),
    ]);

    $metrics = metricsOf('threads')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $post = metricsOf('threads')->postMetrics($this->contextOf($channel), ['t-1'])['t-1'];

    expect($metrics->followers)->toBe(321)
        ->and($metrics->days['2026-11-23']->impressions)->toBe(70)
        ->and($metrics->days['2026-11-23']->reach)->toBeNull()
        ->and($post->impressions)->toBe(40)
        ->and($post->engagement)->toBe(10)
        ->and($post->breakdown)->toBe(['likes' => 6, 'comments' => 1, 'shares' => 3]);
});

it('reads YouTube analytics per day, subscribers and video statistics', function () {
    $channel = $this->insightsChannel($this->team, 'youtube', ['external_id' => 'UC123', 'kind' => 'channel']);

    Http::fake([
        'www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['id' => 'UC123', 'statistics' => ['subscriberCount' => '1200', 'hiddenSubscriberCount' => false]]]]),
        'youtubeanalytics.googleapis.com/v2/reports*' => Http::response([
            'columnHeaders' => [['name' => 'day'], ['name' => 'views'], ['name' => 'likes'], ['name' => 'comments'], ['name' => 'shares']],
            'rows' => [['2026-11-23', 400, 12, 3, 1]],
        ]),
        'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [
            ['id' => 'vid1', 'statistics' => ['viewCount' => '9000', 'likeCount' => '300', 'commentCount' => '21']],
        ]]),
    ]);

    $metrics = metricsOf('youtube')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $posts = metricsOf('youtube')->postMetrics($this->contextOf($channel), ['vid1', 'vid2']);

    expect($metrics->followers)->toBe(1200)
        ->and($metrics->days['2026-11-23']->impressions)->toBe(400)
        ->and($metrics->days['2026-11-23']->engagement)->toBe(16)
        ->and($metrics->days['2026-11-23']->reach)->toBeNull()
        ->and(urldecode(sentTo('youtubeanalytics')[0]->url()))->toContain('ids=channel==UC123')->toContain('startDate=2026-11-23')->toContain('endDate=2026-11-24')
        ->and(array_keys($posts))->toBe(['vid1'])
        ->and($posts['vid1']->videoViews)->toBe(9000)
        ->and($posts['vid1']->engagement)->toBe(321);
});

it('reads LinkedIn Page statistics and says a personal profile has none', function () {
    $page = $this->insightsChannel($this->team, 'linkedin', ['external_id' => 'urn:li:organization:77', 'kind' => 'page']);
    $profile = $this->channelWithTokens($this->team, 'linkedin', new TokenSet('token-2'), ['external_id' => 'urn:li:person:abc']);

    $start = CarbonImmutable::parse('2026-11-23', 'Asia/Kuala_Lumpur')->getTimestampMs();
    $stats = ['impressionCount' => 1000, 'uniqueImpressionsCount' => 640, 'clickCount' => 18, 'likeCount' => 30, 'commentCount' => 4, 'shareCount' => 2, 'engagement' => 0.054];

    Http::fake([
        'api.linkedin.com/rest/networkSizes/*' => Http::response(['firstDegreeSize' => 4321]),
        'api.linkedin.com/rest/organizationalEntityShareStatistics*timeIntervals*' => Http::response(['elements' => [
            ['timeRange' => ['start' => $start, 'end' => $start + 86400000], 'totalShareStatistics' => $stats],
        ]]),
        'api.linkedin.com/rest/organizationalEntityShareStatistics*' => Http::response(['elements' => [
            ['share' => 'urn:li:share:9', 'totalShareStatistics' => [...$stats, 'impressionCount' => 222]],
        ]]),
    ]);

    $source = metricsOf('linkedin');

    expect($source->supportsChannel($page))->toBeTrue()
        ->and($source->supportsChannel($profile))->toBeFalse();

    $metrics = $source->channelMetrics($this->contextOf($page), $this->from, $this->to);
    $posts = $source->postMetrics($this->contextOf($page), ['urn:li:share:9']);

    expect($metrics->followers)->toBe(4321)
        ->and($metrics->days['2026-11-23']->impressions)->toBe(1000)
        ->and($metrics->days['2026-11-23']->reach)->toBe(640)
        ->and($metrics->days['2026-11-23']->clicks)->toBe(18)
        ->and($metrics->days['2026-11-23']->engagement)->toBe(36)
        ->and($posts['urn:li:share:9']->impressions)->toBe(222);

    $request = sentTo('timeIntervals')[0];

    // Rest.li: structure characters as they are, values encoded; and the versioned headers.
    expect($request->url())->toContain("timeIntervals=(timeRange:(start:{$start},")->toContain('organizationalEntity=urn%3Ali%3Aorganization%3A77')
        ->and($request->header('X-Restli-Protocol-Version'))->toBe(['2.0.0'])
        ->and($request->header('LinkedIn-Version')[0])->toMatch('/^\d{6}$/')
        ->and(sentTo('shares=List(')[0]->url())->toContain('shares=List(urn%3Ali%3Ashare%3A9)');
});

it('reads Pinterest account analytics and Pin summaries', function () {
    $channel = $this->insightsChannel($this->team, 'pinterest', ['external_id' => 'pin-user']);

    Http::fake([
        'api.pinterest.com/v5/user_account/analytics*' => Http::response(['all' => ['daily_metrics' => [
            ['date' => '2026-11-23', 'data_status' => 'READY', 'metrics' => ['IMPRESSION' => 800, 'ENGAGEMENT' => 60, 'PIN_CLICK' => 40, 'OUTBOUND_CLICK' => 9, 'SAVE' => 11]],
            ['date' => '2026-11-24', 'data_status' => 'PROCESSING', 'metrics' => []],
        ]]]),
        'api.pinterest.com/v5/user_account' => Http::response(['username' => 'ada', 'follower_count' => 77]),
        'api.pinterest.com/v5/pins/p1/analytics*' => Http::response(['all' => ['summary_metrics' => ['IMPRESSION' => 300, 'PIN_CLICK' => 20, 'OUTBOUND_CLICK' => 4, 'SAVE' => 6]]]),
    ]);

    $metrics = metricsOf('pinterest')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $pin = metricsOf('pinterest')->postMetrics($this->contextOf($channel), ['p1'])['p1'];

    expect($metrics->followers)->toBe(77)
        // The day Pinterest is still counting is left out, not stored as zeros.
        ->and(array_keys($metrics->days))->toBe(['2026-11-23'])
        ->and($metrics->days['2026-11-23']->impressions)->toBe(800)
        ->and($metrics->days['2026-11-23']->engagement)->toBe(60)
        ->and($metrics->days['2026-11-23']->clicks)->toBe(9)
        ->and($metrics->days['2026-11-23']->reach)->toBeNull()
        ->and($pin->impressions)->toBe(300)
        ->and($pin->clicks)->toBe(4)
        ->and($pin->engagement)->toBe(30);
});

it('reads TikTok followers and video numbers, and tells a missing permission apart', function () {
    $channel = $this->insightsChannel($this->team, 'tiktok', ['external_id' => 'open-1']);

    Http::fake([
        'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['follower_count' => 5100]], 'error' => ['code' => 'ok']]),
        'open.tiktokapis.com/v2/video/query/*' => Http::response('{"data":{"videos":[{"id":7300000000000000001,"view_count":15000,"like_count":900,"comment_count":40,"share_count":25}]},"error":{"code":"ok"}}'),
    ]);

    $metrics = metricsOf('tiktok')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $posts = metricsOf('tiktok')->postMetrics($this->contextOf($channel), ['7300000000000000001', 'v_pub_url~private']);

    expect($metrics->followers)->toBe(5100)
        ->and($metrics->days)->toBe([])
        // The ID survives as a string; a publish ID is not asked for.
        ->and(array_map('strval', array_keys($posts)))->toBe(['7300000000000000001'])
        ->and($posts['7300000000000000001']->impressions)->toBe(15000)
        ->and($posts['7300000000000000001']->videoViews)->toBe(15000)
        ->and($posts['7300000000000000001']->engagement)->toBe(965)
        ->and($posts['7300000000000000001']->reach)->toBeNull()
        ->and(sentTo('video/query')[0]->data())->toBe(['filters' => ['video_ids' => ['7300000000000000001']]]);
});

it('turns a TikTok scope refusal into a missing permission, not a dead token', function () {
    $channel = $this->insightsChannel($this->team, 'tiktok', ['external_id' => 'open-1']);

    Http::fake(['open.tiktokapis.com/*' => Http::response(['data' => [], 'error' => ['code' => 'scope_not_authorized', 'message' => 'no']], 401)]);

    expect(fn () => metricsOf('tiktok')->channelMetrics($this->contextOf($channel), $this->from, $this->to))
        ->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('permission_missing'));
});

it('reads X followers and public post counts', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);

    Http::fake([
        'api.x.com/2/users/me*' => Http::response(['data' => ['id' => '42', 'public_metrics' => ['followers_count' => 999, 'following_count' => 1]]]),
        'api.x.com/2/tweets*' => Http::response(['data' => [
            ['id' => '111', 'public_metrics' => ['impression_count' => 1500, 'like_count' => 40, 'reply_count' => 3, 'retweet_count' => 5, 'quote_count' => 1, 'bookmark_count' => 2]],
        ]]),
    ]);

    $metrics = metricsOf('x')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $posts = metricsOf('x')->postMetrics($this->contextOf($channel), ['111', 'not-a-post']);

    expect($metrics->followers)->toBe(999)
        ->and($posts['111']->impressions)->toBe(1500)
        ->and($posts['111']->engagement)->toBe(51)
        ->and($posts['111']->clicks)->toBeNull()
        ->and($posts['111']->breakdown)->toBe(['likes' => 40, 'comments' => 3, 'shares' => 6, 'saves' => 2])
        ->and(urldecode(sentTo('/tweets')[0]->url()))->toContain('ids=111&');
});

it('reads Bluesky followers and public post counts with no impressions', function () {
    $channel = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:ada', 'metadata' => ['service' => 'https://bsky.social']]);

    Http::fake([
        'bsky.social/xrpc/app.bsky.actor.getProfile*' => Http::response(['did' => 'did:plc:ada', 'followersCount' => 64]),
        'bsky.social/xrpc/app.bsky.feed.getPosts*' => Http::response(['posts' => [
            ['uri' => 'at://did:plc:ada/app.bsky.feed.post/3k1', 'likeCount' => 7, 'repostCount' => 2, 'replyCount' => 1, 'quoteCount' => 0],
        ]]),
    ]);

    $metrics = metricsOf('bluesky')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $posts = metricsOf('bluesky')->postMetrics($this->contextOf($channel), ['at://did:plc:ada/app.bsky.feed.post/3k1', 'at://did:plc:ada/app.bsky.feed.post/3k2']);
    $post = $posts['at://did:plc:ada/app.bsky.feed.post/3k1'];

    expect($metrics->followers)->toBe(64)
        ->and($post->engagement)->toBe(10)
        ->and($post->impressions)->toBeNull()
        ->and($post->reach)->toBeNull()
        ->and($post->clicks)->toBeNull()
        // A list is the same name repeated.
        ->and(substr_count(sentTo('getPosts')[0]->url(), 'uris='))->toBe(2);
});

it('reads Mastodon followers and status counts, skipping a deleted status', function () {
    $this->enableConnector('mastodon');

    $app = ConnectorApp::query()->create([
        'platform' => 'mastodon', 'label' => 'mastodon.example.org', 'instance_host' => 'mastodon.example.org',
        'credentials' => ['client_id' => 'masto-client-id', 'client_secret' => 'masto-client-secret-0123'],
    ]);

    $channel = $this->channelWithTokens($this->team, 'mastodon', new TokenSet('token-1'), [
        'external_id' => '9@mastodon.example.org', 'connector_app_id' => $app->id,
    ]);

    Http::fake([
        'mastodon.example.org/api/v1/accounts/verify_credentials' => Http::response(['id' => '9', 'followers_count' => 88]),
        'mastodon.example.org/api/v1/statuses/s1' => Http::response(['id' => 's1', 'favourites_count' => 4, 'reblogs_count' => 2, 'replies_count' => 1]),
        'mastodon.example.org/api/v1/statuses/s2' => Http::response(['error' => 'Record not found'], 404),
    ]);

    $metrics = metricsOf('mastodon')->channelMetrics($this->contextOf($channel), $this->from, $this->to);
    $posts = metricsOf('mastodon')->postMetrics($this->contextOf($channel), ['s1']);
    $gone = metricsOf('mastodon')->postMetrics($this->contextOf($channel), ['s2']);

    expect($metrics->followers)->toBe(88)
        ->and($posts['s1']->engagement)->toBe(7)
        ->and($posts['s1']->impressions)->toBeNull()
        ->and($gone)->toBe([]);
});

it('reads Google Business performance per day with no followers', function () {
    $channel = $this->insightsChannel($this->team, 'google_business', ['external_id' => '314', 'kind' => 'location', 'metadata' => ['location' => 'locations/314', 'account' => 'accounts/1']]);

    $series = fn (string $metric, array $values) => ['dailyMetric' => $metric, 'timeSeries' => ['datedValues' => array_map(
        fn (array $value) => ['date' => ['year' => 2026, 'month' => 11, 'day' => $value[0]], ...($value[1] === null ? [] : ['value' => (string) $value[1]])],
        $values,
    )]];

    Http::fake(['businessprofileperformance.googleapis.com/v1/locations/314:fetchMultiDailyMetricsTimeSeries*' => Http::response(['multiDailyMetricTimeSeries' => [['dailyMetricTimeSeries' => [
        $series('BUSINESS_IMPRESSIONS_MOBILE_SEARCH', [[23, 50], [24, null]]),
        $series('BUSINESS_IMPRESSIONS_DESKTOP_MAPS', [[23, 10], [24, null]]),
        $series('WEBSITE_CLICKS', [[23, 6], [24, null]]),
        $series('CALL_CLICKS', [[23, 2], [24, null]]),
    ]]]])]);

    $source = metricsOf('google_business');
    $metrics = $source->channelMetrics($this->contextOf($channel), $this->from, $this->to);

    expect($metrics->followers)->toBeNull()
        // The day Google has nothing for yet is left out.
        ->and(array_keys($metrics->days))->toBe(['2026-11-23'])
        ->and($metrics->days['2026-11-23']->impressions)->toBe(60)
        ->and($metrics->days['2026-11-23']->clicks)->toBe(6)
        ->and($metrics->days['2026-11-23']->engagement)->toBe(8)
        ->and($metrics->days['2026-11-23']->breakdown)->toBe(['website_clicks' => 6, 'calls' => 2])
        ->and($source->postMetrics($this->contextOf($channel), ['accounts/1/locations/314/localPosts/1']))->toBe([])
        ->and(substr_count(sentTo('fetchMultiDaily')[0]->url(), 'dailyMetrics='))->toBe(7);
});

it('classifies refusals: dead token, rate limit, missing permission', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $call = fn () => metricsOf('x')->channelMetrics($this->contextOf($channel), $this->from, $this->to);

    Http::fake(['api.x.com/*' => Http::sequence()
        ->push(['title' => 'Unauthorized'], 401)
        ->push(['title' => 'Too Many Requests'], 429, ['Retry-After' => '120'])
        ->push(['title' => 'Forbidden'], 403)]);

    expect($call)->toThrow(AuthExpired::class)
        ->and($call)->toThrow(fn (RateLimited $e) => expect($e->retryAfter)->toBe(120))
        ->and($call)->toThrow(fn (PermanentError $e) => expect($e->reason)->toBe('permission_missing'));
});
