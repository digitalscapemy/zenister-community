<?php

namespace App\Api\Resources;

use App\Api\ApiTime;
use App\Api\PublicId;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Enums\ChannelStatus;
use App\Enums\PostTargetStatus;
use App\Models\Channel;
use App\Models\PostTarget;

/**
 * The Channel object of the public API (docs/API.md section 4.3), its
 * health and its options. Never anything of the channel's credentials but
 * when the token runs out.
 *
 * `sets` is null until Sets exist; `capabilities.inbox` is empty until the
 * inbox does.
 */
class ChannelResource
{
    public function __construct(
        private ConnectorRegistry $registry,
        private ChannelContexts $contexts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Channel $channel): array
    {
        $capabilities = $this->registry->has($channel->platform)
            ? $this->registry->get($channel->platform)->manifest()->definition->capabilities
            : [];

        return [
            'id' => PublicId::encode(PublicId::CHANNEL, $channel->id),
            'platform' => $channel->platform,
            'account_type' => $channel->kind,
            'name' => $channel->name,
            'handle' => $channel->handle,
            'avatar_url' => $channel->avatar_url,
            'profile_url' => $channel->profile_url,
            'status' => $this->status($channel),
            'sets' => null,
            'capabilities' => [
                'publish' => $this->registry->publisher($channel->platform) !== null,
                'inbox' => [],
                'insights' => in_array('insights', $capabilities, true),
            ],
            'token_expires_at' => ApiTime::format($channel->credential?->expires_at),
            'connected_at' => ApiTime::format($channel->created_at),
            'connected_by' => PublicId::encode(PublicId::MEMBER, $channel->connected_by),
            'last_published_at' => ApiTime::format($channel->last_published_at),
            'created_at' => ApiTime::format($channel->created_at),
            'updated_at' => ApiTime::format($channel->updated_at),
        ];
    }

    /**
     * What is known about the connection, from what Zenister has stored:
     * nothing here asks the platform (`POST /channels/{id}/check` does).
     *
     * @return array<string, mixed>
     */
    public function health(Channel $channel): array
    {
        $since = now()->subDays(7);

        // Plain rows: the counts are keyed by the stored status.
        $recent = PostTarget::query()
            ->toBase()
            ->where('team_id', $channel->team_id)
            ->where('channel_id', $channel->id)
            ->whereIn('status', [PostTargetStatus::Published->value, PostTargetStatus::Failed->value])
            ->where('updated_at', '>=', $since)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $failed = (int) ($recent[PostTargetStatus::Failed->value] ?? 0);
        $total = $failed + (int) ($recent[PostTargetStatus::Published->value] ?? 0);

        $expiresAt = $channel->credential?->expires_at;
        $reconnect = $channel->status === ChannelStatus::ReconnectRequired;

        return [
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $channel->id),
            'status' => $this->status($channel),
            'checked_at' => ApiTime::format($channel->last_health_check_at),
            'checks' => [
                [
                    'name' => 'token',
                    'status' => $reconnect ? 'error' : 'ok',
                    'detail' => match (true) {
                        $reconnect => $channel->last_health_error ?? 'The channel needs to be reconnected.',
                        $expiresAt !== null && $expiresAt->isFuture() => 'Expires in '.(int) now()->diffInDays($expiresAt, true).' days.',
                        default => null,
                    },
                ],
                [
                    'name' => 'last_check',
                    'status' => match (true) {
                        $channel->last_health_error === null => 'ok',
                        $reconnect => 'error',
                        default => 'warning',
                    },
                    'detail' => $channel->last_health_error,
                ],
                [
                    'name' => 'recent_publishes',
                    'status' => $failed === 0 ? 'ok' : ($failed === $total ? 'error' : 'warning'),
                    'detail' => "{$failed} of {$total} failed in the last 7 days.",
                ],
                [
                    'name' => 'platform_rate_limit',
                    'status' => $channel->rate_limited_until !== null && $channel->rate_limited_until->isFuture() ? 'warning' : 'ok',
                    'detail' => $channel->rate_limited_until !== null && $channel->rate_limited_until->isFuture()
                        ? 'The platform is limiting this account until '.ApiTime::format($channel->rate_limited_until).'.'
                        : null,
                ],
            ],
            'missing_permissions' => [],
            'daily_posts' => null,
            'publish_failure_rate_7d' => $total === 0 ? 0.0 : round($failed / $total, 4),
            'reconnect_url' => null,
        ];
    }

    /**
     * What the channel's platform accepts (docs/API.md E10): the kinds of
     * post with their limits, and the options a target may carry. All from
     * the connector's manifest and the account's stored limits: no call to
     * the platform.
     *
     * @return array<string, mixed>
     */
    public function options(Channel $channel): array
    {
        $manifest = $this->registry->has($channel->platform) ? $this->registry->get($channel->platform)->manifest() : null;
        $publisher = $this->registry->publisher($channel->platform);
        $limits = $publisher instanceof Publisher ? rescue(fn () => $publisher->channelLimits($this->contexts->for($channel)), [], false) : [];

        return [
            'channel_id' => PublicId::encode(PublicId::CHANNEL, $channel->id),
            'platform' => $channel->platform,
            'fetched_at' => ApiTime::format(now()),
            'features' => ['thread' => $publisher !== null && ($manifest?->features['thread'] ?? false) === true],
            'post_types' => array_map(fn (PostType $type) => [
                ...$type->toArray(),
                'text_max' => isset($limits['text_max']) ? (int) $limits['text_max'] : $type->textMax,
            ], $publisher === null || $manifest === null ? [] : $manifest->postTypes),
            'fields' => array_map(fn (OptionField $field) => $field->toArray(), $publisher === null || $manifest === null ? [] : $manifest->options),
        ];
    }

    /**
     * `disconnected_at` is what really ends a channel, whatever its status says.
     */
    private function status(Channel $channel): string
    {
        return $channel->disconnected_at !== null ? ChannelStatus::Disconnected->value : $channel->status->value;
    }
}
