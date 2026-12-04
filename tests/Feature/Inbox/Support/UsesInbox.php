<?php

namespace Tests\Feature\Inbox\Support;

use App\Connectors\Runtime\TokenSet;
use App\Entitlements\Feature;
use App\Entitlements\TeamEntitlements;
use App\Models\Channel;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Shared setup for the inbox tests: a workspace whose plan includes the
 * inbox, and channels of the platforms that have one. Used together with
 * ConnectsChannels and RealChannels; nothing here reaches a platform.
 */
trait UsesInbox
{
    public const FB_SCOPES = ['pages_show_list', 'pages_manage_posts', 'pages_manage_engagement', 'pages_read_user_content', 'pages_manage_metadata', 'pages_messaging'];

    public const IG_SCOPES = ['instagram_business_basic', 'instagram_business_manage_comments', 'instagram_business_manage_messages'];

    public function withInbox(Team $team, bool $included = true): void
    {
        $this->planFor($team, [Feature::Inbox->value => $included, TeamEntitlements::CONNECTORS => '*']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $credentials
     */
    public function facebookPage(Team $team, array $attributes = [], array $credentials = []): Channel
    {
        $this->enableConnector('facebook', ['app_id' => 'fb-id', 'app_secret' => 'fb-secret-0123456789', ...$credentials]);

        return $this->channelWithTokens($team, 'facebook', new TokenSet('page-token-111'), [
            'external_id' => '111', 'kind' => 'page', 'name' => 'Corner Bakery', 'scopes' => self::FB_SCOPES, ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $credentials
     */
    public function instagramAccount(Team $team, array $attributes = [], array $credentials = []): Channel
    {
        $this->enableConnector('instagram', ['app_id' => 'ig-id', 'app_secret' => 'ig-secret-0123456789', ...$credentials]);

        return $this->channelWithTokens($team, 'instagram', new TokenSet('ig-token', expiresAt: CarbonImmutable::now()->addDays(50), refreshable: true), [
            'external_id' => '17841400000000001', 'kind' => 'business', 'name' => 'Corner Bakery', 'handle' => '@cornerbakery', 'scopes' => self::IG_SCOPES, ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function youtubeChannel(Team $team, array $attributes = []): Channel
    {
        $this->enableConnector('youtube', ['client_id' => 'yt-id', 'client_secret' => 'yt-secret-0123']);

        return $this->channelWithTokens($team, 'youtube', new TokenSet('yt-token', 'yt-refresh', CarbonImmutable::now()->addHour(), refreshable: true), [
            'external_id' => 'UCchannel', 'kind' => 'channel', 'name' => 'Corner Bakery TV',
            'scopes' => ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly', 'https://www.googleapis.com/auth/youtube.force-ssl'],
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function googleLocation(Team $team, array $attributes = []): Channel
    {
        $this->enableConnector('google_business', ['client_id' => 'gbp-id', 'client_secret' => 'gbp-secret-0123']);

        return $this->channelWithTokens($team, 'google_business', new TokenSet('gbp-token', 'gbp-refresh', CarbonImmutable::now()->addHour(), refreshable: true), [
            'external_id' => '222', 'kind' => 'location', 'name' => 'Corner Bakery, Main Street',
            'scopes' => ['https://www.googleapis.com/auth/business.manage'],
            'metadata' => ['account' => 'accounts/1', 'location' => 'locations/222'],
            ...$attributes,
        ]);
    }

    /**
     * The recorded requests whose address contains the given text.
     *
     * @return list<Request>
     */
    public function requestsTo(string $path, ?string $method = null): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), $path) && ($method === null || $request->method() === $method))
            ->map(fn (array $pair) => $pair[0])
            ->values()
            ->all();
    }
}
