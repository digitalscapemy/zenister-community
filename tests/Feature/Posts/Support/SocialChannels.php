<?php

namespace Tests\Feature\Posts\Support;

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\TokenSet;
use App\Models\Channel;
use App\Models\Post;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Channels of the X, LinkedIn, Pinterest and Tumblr connectors, as a
 * connect flow would leave them. Used with `Http::fake`: nothing here ever
 * reaches a platform.
 */
trait SocialChannels
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function xChannel(Team $team, array $attributes = [], ?TokenSet $tokens = null): Channel
    {
        $this->enableConnector('x', ['client_id' => 'x-client-id', 'client_secret' => 'x-client-secret-0123']);

        return $this->channelWithTokens($team, 'x', $tokens ?? new TokenSet(
            accessToken: 'x-access',
            refreshToken: 'x-refresh',
            expiresAt: CarbonImmutable::now()->addHours(2),
            refreshable: true,
        ), [
            'external_id' => '2244994945',
            'name' => 'Ada Lovelace',
            'handle' => '@ada',
            'scopes' => ['tweet.read', 'tweet.write', 'users.read', 'media.write', 'offline.access'],
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function linkedinChannel(Team $team, array $attributes = [], ?TokenSet $tokens = null): Channel
    {
        $this->enableConnector('linkedin', ['client_id' => 'li-client-id', 'client_secret' => 'li-client-secret-0123']);

        return $this->channelWithTokens($team, 'linkedin', $tokens ?? new TokenSet(
            accessToken: 'li-access',
            expiresAt: CarbonImmutable::now()->addDays(60),
        ), [
            'external_id' => 'urn:li:person:abc123',
            'name' => 'Ada Lovelace',
            'metadata' => ['account_type' => 'member'],
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function pinterestChannel(Team $team, array $attributes = []): Channel
    {
        $this->enableConnector('pinterest', ['app_id' => 'pin-app-id', 'app_secret' => 'pin-app-secret-0123']);

        return $this->channelWithTokens($team, 'pinterest', new TokenSet(
            accessToken: 'pin-access',
            refreshToken: 'pin-refresh',
            expiresAt: CarbonImmutable::now()->addDays(30),
            refreshable: true,
        ), ['external_id' => '549755885175', 'name' => 'Ada Pins', 'handle' => '@adapins', ...$attributes]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function tumblrChannel(Team $team, array $attributes = []): Channel
    {
        $this->enableConnector('tumblr', ['consumer_key' => 'tu-key', 'consumer_secret' => 'tu-secret-0123']);

        return $this->channelWithTokens($team, 'tumblr', new TokenSet(
            accessToken: 'tu-access',
            refreshToken: 'tu-refresh',
            expiresAt: CarbonImmutable::now()->addMinutes(40),
            refreshable: true,
        ), [
            'external_id' => 't:blog-uuid-1',
            'kind' => 'blog',
            'name' => 'Ada Writes',
            'handle' => 'adawrites',
            'metadata' => ['blog_name' => 'adawrites'],
            ...$attributes,
        ]);
    }

    public function contextFor(Channel $channel): ChannelContext
    {
        return app(ChannelContexts::class)->for($channel->fresh());
    }

    /**
     * A post for one channel with platform options, scheduled and due.
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $extra
     */
    public function dueWithOptions(User $user, Team $team, Channel $channel, string $text, array $options = [], array $extra = []): Post
    {
        $post = $this->scheduled($user, $team, [$channel], text: $text, extra: [
            'targets' => [['channel_id' => $channel->id, 'options' => $options]],
            ...$extra,
        ]);

        $this->makeDue($post);

        return $post;
    }
}
