<?php

use App\Enums\ChannelStatus;
use App\Insights\DateRange;
use App\Insights\InsightsReport;
use App\Models\InsightsSyncState;
use Carbon\CarbonImmutable;
use Tests\Feature\Insights\SeedsInsights;

uses(SeedsInsights::class);

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->insightsPlan($this->team);

    // Noon on 24 November in Kuala Lumpur.
    $this->travelTo(CarbonImmutable::parse('2026-11-24 04:00:00', 'UTC'));
    $this->range = DateRange::resolve('7d', null, null, 'Asia/Kuala_Lumpur');
});

it('resolves presets and custom ranges in the workspace timezone', function () {
    $zone = 'Asia/Kuala_Lumpur';
    $keys = fn (DateRange $range) => [$range->fromKey(), $range->toKey(), $range->preset];

    expect($keys(DateRange::resolve('7d', null, null, $zone)))->toBe(['2026-11-18', '2026-11-24', '7d'])
        ->and($keys(DateRange::resolve(null, null, null, $zone)))->toBe(['2026-10-26', '2026-11-24', '30d'])
        ->and($keys(DateRange::resolve('90d', null, null, $zone)))->toBe(['2026-08-27', '2026-11-24', '90d'])
        ->and($keys(DateRange::resolve('this_month', null, null, $zone)))->toBe(['2026-11-01', '2026-11-24', 'this_month'])
        ->and($keys(DateRange::resolve('last_month', null, null, $zone)))->toBe(['2026-10-01', '2026-10-31', 'last_month'])
        ->and($keys(DateRange::resolve('custom', '2026-11-03', '2026-11-09', $zone)))->toBe(['2026-11-03', '2026-11-09', 'custom'])
        // Dates alone mean a custom range; the future is cut off at today.
        ->and($keys(DateRange::resolve(null, '2026-11-20', '2026-12-31', $zone)))->toBe(['2026-11-20', '2026-11-24', 'custom'])
        // Too long: cut at its start. Nonsense: the default.
        ->and($keys(DateRange::resolve('custom', '2020-01-01', '2026-11-24', $zone)))->toBe(['2025-11-24', '2026-11-24', 'custom'])
        ->and($keys(DateRange::resolve('custom', '2026-11-09', '2026-11-03', $zone)))->toBe(['2026-10-26', '2026-11-24', '30d'])
        ->and($keys(DateRange::resolve('custom', '2026-02-31', 'yesterday', $zone)))->toBe(['2026-10-26', '2026-11-24', '30d'])
        ->and($keys(DateRange::resolve('everything', null, null, $zone)))->toBe(['2026-10-26', '2026-11-24', '30d']);

    $range = DateRange::resolve('7d', null, null, $zone);

    expect($range->days())->toBe(7)
        ->and($range->previous()->fromKey())->toBe('2026-11-11')
        ->and($range->previous()->toKey())->toBe('2026-11-17')
        // The day starts at midnight in Kuala Lumpur, 16:00 UTC the day before.
        ->and($range->startsAt()->toIso8601String())->toBe('2026-11-17T16:00:00+00:00')
        ->and($range->endsBefore()->toIso8601String())->toBe('2026-11-24T16:00:00+00:00');

    // In another timezone "today" is another day.
    expect(DateRange::resolve('7d', null, null, 'America/Los_Angeles')->toKey())->toBe('2026-11-23');
});

it('adds up what was reported and keeps what was not as null', function () {
    $facebook = $this->insightsChannel($this->team, 'facebook', ['external_id' => '1001']);
    $bluesky = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:ada']);

    // Previous period.
    $this->channelDay($facebook, '2026-11-15', ['impressions' => 100, 'engagement' => 10, 'followers' => 900]);
    // This period.
    $this->channelDay($facebook, '2026-11-20', ['impressions' => 300, 'engagement' => 30, 'followers' => 950]);
    $this->channelDay($facebook, '2026-11-23', ['impressions' => 200, 'engagement' => null, 'followers' => 1000]);
    $this->channelDay($bluesky, '2026-11-23', ['engagement' => 12, 'followers' => 60]);
    // Outside both periods.
    $this->channelDay($facebook, '2026-11-01', ['impressions' => 99999]);

    // 23:30 UTC on the 19th is the morning of the 20th in Kuala Lumpur.
    $this->publishedTarget($facebook, '1001_1', '2026-11-19 23:30:00');
    $this->publishedTarget($bluesky, 'at://x/1', '2026-11-23 03:00:00');
    $this->publishedTarget($facebook, '1001_0', '2026-11-12 03:00:00');
    $this->publishedTarget($facebook, '1001_test', '2026-11-22 03:00:00', livemode: false);

    $summary = app(InsightsReport::class)->summary($this->team, $this->range);

    expect($summary['totals'])->toBe(['impressions' => 500, 'reach' => null, 'engagement' => 42, 'clicks' => null, 'followers' => 1060])
        ->and($summary['previous'])->toBe(['impressions' => 100, 'reach' => null, 'engagement' => 10, 'clicks' => null, 'followers' => 900])
        // Facebook +100 since the period before; Bluesky has one reading, so no movement to report.
        ->and($summary['follower_change'])->toBe(100)
        ->and($summary['posts_published'])->toBe(2)
        ->and($summary['previous_posts_published'])->toBe(1)
        ->and($summary['daily'])->toHaveCount(7)
        ->and($summary['daily'][2])->toBe(['date' => '2026-11-20', 'impressions' => 300, 'reach' => null, 'engagement' => 30, 'clicks' => null, 'followers' => 950, 'posts' => 1])
        // A day nobody reported: nulls, and the followers known so far carry on.
        ->and($summary['daily'][3])->toBe(['date' => '2026-11-21', 'impressions' => null, 'reach' => null, 'engagement' => null, 'clicks' => null, 'followers' => 950, 'posts' => 0])
        ->and($summary['daily'][5]['followers'])->toBe(1060)
        ->and($summary['daily'][0]['followers'])->toBe(900);

    $only = app(InsightsReport::class)->summary($this->team, $this->range, [$bluesky->id]);

    expect($only['totals'])->toBe(['impressions' => null, 'reach' => null, 'engagement' => 12, 'clicks' => null, 'followers' => 60])
        ->and($only['follower_change'])->toBe(0)
        ->and($only['posts_published'])->toBe(1);

    $rows = collect(app(InsightsReport::class)->channelRows($this->team, $this->range))->keyBy('channel_id');

    expect($rows[$facebook->id]['totals']['impressions'])->toBe(500)
        ->and($rows[$facebook->id]['follower_change'])->toBe(100)
        ->and($rows[$facebook->id]['posts'])->toBe(1)
        ->and($rows[$facebook->id]['engagement_rate'])->toBe(0.06)
        // No impressions, so no rate: not a division by zero and not 0%.
        ->and($rows[$bluesky->id]['engagement_rate'])->toBeNull()
        ->and($rows[$bluesky->id]['totals']['impressions'])->toBeNull();
});

it('keeps the history of a channel that was disconnected or connected again', function () {
    $old = $this->insightsChannel($this->team, 'x', ['external_id' => '42', 'name' => 'Old name', 'status' => ChannelStatus::Disconnected, 'disconnected_at' => now()->subDays(3)]);
    $live = $this->insightsChannel($this->team, 'x', ['external_id' => '42', 'name' => 'Ada']);
    $gone = $this->insightsChannel($this->team, 'x', ['external_id' => '77', 'name' => 'Gone', 'status' => ChannelStatus::Disconnected, 'disconnected_at' => now()->subDays(2)]);
    $empty = $this->insightsChannel($this->team, 'x', ['external_id' => '88', 'name' => 'Never synced', 'status' => ChannelStatus::Disconnected, 'disconnected_at' => now()]);

    $this->channelDay($old, '2026-11-19', ['engagement' => 4, 'followers' => 10]);
    $this->channelDay($live, '2026-11-23', ['engagement' => 6, 'followers' => 15]);
    $this->channelDay($gone, '2026-11-20', ['engagement' => 9, 'followers' => 3]);
    $this->latestMetrics($this->publishedTarget($old, '111', '2026-11-19 03:00:00'), ['engagement' => 4]);

    $report = app(InsightsReport::class);
    $channels = collect($report->channels($this->team))->keyBy('id');

    // The reconnected account is one channel; a disconnected one with history is still listed; one without is not.
    expect($channels->keys()->sort()->values()->all())->toBe(collect([$live->id, $gone->id])->sort()->values()->all())
        ->and($channels[$gone->id]['status'])->toBe('disconnected')
        ->and($channels[$gone->id]['connected'])->toBeFalse()
        ->and($channels[$live->id]['name'])->toBe('Ada');

    $summary = $report->summary($this->team, $this->range, [$live->id]);

    expect($summary['totals']['engagement'])->toBe(10)
        ->and($summary['follower_change'])->toBe(5)
        ->and($summary['posts_published'])->toBe(1)
        ->and($report->summary($this->team, $this->range)['totals']['engagement'])->toBe(19)
        // The old row's post is shown under the live channel.
        ->and($report->posts($this->team, $this->range, [$live->id])['data'][0]['channel_id'])->toBe($live->id)
        ->and($report->posts($this->team, $this->range, [$gone->id])['total'])->toBe(0);
});

it('lists published posts with their newest numbers, sorted and searched', function () {
    $channel = $this->insightsChannel($this->team, 'x', ['external_id' => '42']);
    $other = $this->insightsChannel($this->team, 'bluesky', ['external_id' => 'did:plc:ada']);

    $a = $this->publishedTarget($channel, '1', '2026-11-20 03:00:00', "Launch   day\nis here");
    $b = $this->publishedTarget($channel, '2', '2026-11-22 03:00:00', 'Behind the scenes');
    $c = $this->publishedTarget($other, 'at://x/3', '2026-11-23 03:00:00', 'Launch recap');
    $this->publishedTarget($channel, '4', '2026-11-10 03:00:00', 'Too early');
    $this->publishedTarget($channel, '5', '2026-11-21 03:00:00', 'Test key', livemode: false);

    $this->latestMetrics($a, ['impressions' => 900, 'engagement' => 20, 'breakdown' => ['likes' => 20]]);
    $this->latestMetrics($c, ['engagement' => 50]);

    $report = app(InsightsReport::class);
    $ids = fn (array $result) => array_column($result['data'], 'id');

    $newest = $report->posts($this->team, $this->range);

    expect($ids($newest))->toBe([$c->id, $b->id, $a->id])
        ->and($newest['total'])->toBe(3)
        ->and($newest['truncated'])->toBeFalse()
        ->and($newest['data'][2])->toMatchArray([
            'text' => 'Launch day is here', 'platform' => 'x', 'permalink' => 'https://example.test/1',
            'metrics' => ['impressions' => 900, 'reach' => null, 'engagement' => 20, 'clicks' => null, 'video_views' => null],
            'breakdown' => ['likes' => 20],
        ])
        // Not synced yet: every number is null, not 0.
        ->and($newest['data'][1]['metrics']['engagement'])->toBeNull()
        ->and($newest['data'][1]['synced_at'])->toBeNull()
        // Highest first; a post without the number goes last.
        ->and($ids($report->posts($this->team, $this->range, null, 'engagement')))->toBe([$c->id, $a->id, $b->id])
        ->and($ids($report->posts($this->team, $this->range, null, 'impressions')))->toBe([$a->id, $c->id, $b->id])
        ->and($ids($report->posts($this->team, $this->range, null, 'published_at', 'LAUNCH')))->toBe([$c->id, $a->id])
        ->and($ids($report->posts($this->team, $this->range, [$channel->id])))->toBe([$b->id, $a->id])
        ->and($ids($report->posts($this->team, $this->range, null, 'engagement', null, 1)))->toBe([$c->id]);
});

it('says what stands between a channel and its numbers', function () {
    $ready = $this->insightsChannel($this->team, 'x', ['external_id' => '1']);
    $pending = $this->insightsChannel($this->team, 'x', ['external_id' => '2']);
    $noScope = $this->insightsChannel($this->team, 'facebook', ['external_id' => '3', 'scopes' => ['pages_show_list']]);
    $reconnect = $this->insightsChannel($this->team, 'x', ['external_id' => '4', 'status' => ChannelStatus::ReconnectRequired]);
    $telegram = $this->insightsChannel($this->team, 'telegram', ['external_id' => '-100']);
    $profile = $this->insightsChannel($this->team, 'linkedin', ['external_id' => 'urn:li:person:abc']);
    $refused = $this->insightsChannel($this->team, 'threads', ['external_id' => '7']);
    $failed = $this->insightsChannel($this->team, 'x', ['external_id' => '8']);

    $state = fn ($channel, array $values) => InsightsSyncState::query()->create(['channel_id' => $channel->id, 'team_id' => $this->team->id, 'platform' => $channel->platform])->forceFill($values)->save();

    $state($ready, ['status' => 'ok', 'last_synced_at' => now()]);
    $state($refused, ['status' => 'missing_scope']);
    $state($failed, ['status' => 'failed', 'last_error' => 'X is having problems (HTTP 503). Try again in a moment.']);

    $channels = collect(app(InsightsReport::class)->channels($this->team))->keyBy('id');

    expect($channels[$ready->id]['status'])->toBe('ready')
        ->and($channels[$ready->id]['message'])->toBeNull()
        ->and($channels[$ready->id]['synced_at'])->not->toBeNull()
        ->and($channels[$ready->id]['reported'])->toBe(['impressions', 'engagement', 'followers'])
        ->and($channels[$pending->id]['status'])->toBe('pending')
        ->and($channels[$noScope->id]['status'])->toBe('missing_scope')
        ->and($channels[$noScope->id]['message'])->toStartWith('Reconnect to enable insights')
        ->and($channels[$refused->id]['status'])->toBe('missing_scope')
        ->and($channels[$reconnect->id]['status'])->toBe('reconnect')
        ->and($channels[$telegram->id]['status'])->toBe('unsupported')
        ->and($channels[$telegram->id]['reported'])->toBe([])
        ->and($channels[$profile->id]['status'])->toBe('unsupported')
        ->and($channels[$profile->id]['message'])->toBe('LinkedIn does not report numbers for this kind of account.')
        ->and($channels[$failed->id]['status'])->toBe('failed')
        ->and($channels[$failed->id]['message'])->toContain('HTTP 503');
});
