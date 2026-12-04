<?php

namespace Tests\Feature\Posts\Support;

use App\Connectors\Runtime\TokenSet;
use App\Models\Channel;
use App\Models\ConnectorApp;
use App\Models\Team;
use Carbon\CarbonImmutable;

/**
 * Channels of the four real connectors, as a connect flow would leave them.
 * Used with `Http::fake`: nothing here ever reaches a platform.
 */
trait RealChannels
{
    public const BSKY_DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';

    public const BSKY_PDS = 'https://morel.us-east.host.bsky.network';

    public function blueskyChannel(Team $team): Channel
    {
        $this->enableConnector('bluesky');
        $this->fakeDns();

        return $this->channelWithTokens($team, 'bluesky', new TokenSet(
            accessToken: $this->fakeJwt(now()->addHours(2)->getTimestamp(), self::BSKY_DID),
            refreshToken: $this->fakeJwt(now()->addDays(60)->getTimestamp(), self::BSKY_DID),
            expiresAt: CarbonImmutable::now()->addHours(2),
            refreshable: true,
            refreshAt: CarbonImmutable::now()->addDay(),
        ), [
            'external_id' => self::BSKY_DID,
            'name' => 'Ada',
            'handle' => '@ada.bsky.social',
            'metadata' => ['service' => self::BSKY_PDS],
        ]);
    }

    public function mastodonChannel(Team $team, int $maxCharacters = 500): Channel
    {
        $this->enableConnector('mastodon', ['app_name' => 'Zenister Test']);
        $this->fakeDns();

        $app = ConnectorApp::query()->create([
            'platform' => 'mastodon',
            'label' => 'mastodon.example.org',
            'instance_host' => 'mastodon.example.org',
            'credentials' => ['client_id' => 'masto-client-id', 'client_secret' => 'masto-client-secret-0123'],
        ]);

        return $this->channelWithTokens($team, 'mastodon', new TokenSet('masto-access-token'), [
            'connector_app_id' => $app->id,
            'external_id' => '109@mastodon.example.org',
            'name' => 'Ada',
            'handle' => '@ada@mastodon.example.org',
            'metadata' => ['instance' => 'mastodon.example.org', 'max_characters' => $maxCharacters],
        ]);
    }

    public function telegramChannel(Team $team): Channel
    {
        $this->enableConnector('telegram', ['bot_token' => '123456:AAF-test-token-0123456789abcdefghij', 'bot_username' => 'ZenisterBot']);

        return $this->channelWithTokens($team, 'telegram', new TokenSet, ['external_id' => '-1001234567890', 'kind' => 'channel', 'name' => 'Ada News']);
    }

    public function wordpressChannel(Team $team): Channel
    {
        $this->enableConnector('wordpress');
        $this->fakeDns();

        return $this->channelWithTokens($team, 'wordpress', new TokenSet(accessToken: 'abcd efgh ijkl mnop qrst uvwx', extra: ['username' => 'ada']), [
            'external_id' => 'blog.example.org#3',
            'kind' => 'blog',
            'name' => "Ada's Blog",
            'metadata' => ['site_url' => 'https://blog.example.org', 'api_root' => 'https://blog.example.org/wp-json', 'wp_user_id' => 3],
        ]);
    }
}
