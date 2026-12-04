<?php

namespace App\Mcp\Support;

use App\Connectors\ConnectorCatalog;
use App\Models\Channel;
use App\Models\Team;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Turns what an agent calls a channel into the channel it means, inside one
 * workspace (docs/API.md section 6.4). A selector is:
 *
 *   a channel ID                          "0199c3f2-..."
 *   a platform                            "instagram"
 *   a handle or a name, or part of one    "@kedaikopiaman", "Kedai Kopi"
 *   a platform with a name or handle      {"platform": "instagram", "name": "Aman"}
 *
 * The rule has no exceptions: exactly one match goes ahead; more than one
 * fails with `ambiguous_channel` and the candidates; none fails with
 * `channel_not_found` and what is available. It never picks the first, the
 * newest or the most used. Only connected channels can be selected.
 */
class ChannelSelector
{
    /** Other things people call a platform. */
    private const ALIASES = [
        'twitter' => 'x',
        'fb' => 'facebook',
        'ig' => 'instagram',
        'insta' => 'instagram',
        'gbp' => 'google_business',
        'google' => 'google_business',
        'google_my_business' => 'google_business',
        'google_business_profile' => 'google_business',
        'yt' => 'youtube',
        'wp' => 'wordpress',
    ];

    /** How many channels an error lists at most. */
    private const LISTED = 25;

    public function __construct(private ConnectorCatalog $catalog) {}

    /**
     * @throws ToolError ambiguous_channel|channel_not_found|validation_failed
     */
    public function one(Team $team, mixed $selector): Channel
    {
        [$label, $matches, $platform] = $this->matches($team, $selector);

        if ($matches->count() === 1) {
            /** @var Channel $channel */
            $channel = $matches->first();

            return $channel;
        }

        if ($matches->count() > 1) {
            throw new ToolError(
                'ambiguous_channel',
                "\"{$label}\" matches {$matches->count()} channels. Ask the user which one, then call again with its channel_id.",
                422,
                ['selector' => $selector, 'candidates' => self::describe($matches)],
            );
        }

        $available = $this->connected($team)
            ->when($platform !== null, fn (Collection $channels) => $channels->where('platform', $platform)->values());

        throw new ToolError(
            'channel_not_found',
            $available->isEmpty()
                ? "No connected channel matches \"{$label}\"".($platform !== null ? ', and nothing is connected on that platform.' : ', and this workspace has no connected channels.').' The user can connect one in Zenister, under Channels.'
                : "No connected channel matches \"{$label}\". Pick one of the available channels by its channel_id.",
            404,
            ['selector' => $selector, 'available' => self::describe($available)],
        );
    }

    /**
     * Every selector must resolve, or nothing does. The same channel named
     * twice counts once.
     *
     * @param  array<array-key, mixed>  $selectors
     * @return list<Channel>
     *
     * @throws ToolError
     */
    public function many(Team $team, array $selectors): array
    {
        $channels = [];

        foreach ($selectors as $selector) {
            $channel = $this->one($team, $selector);
            $channels[$channel->id] = $channel;
        }

        return array_values($channels);
    }

    /**
     * The compact description of a channel used in answers and errors.
     *
     * @return array{channel_id: string, platform: string, name: string, handle: string|null, status: string}
     */
    public static function summary(Channel $channel): array
    {
        return [
            'channel_id' => $channel->id,
            'platform' => $channel->platform,
            'name' => $channel->name,
            'handle' => $channel->handle,
            'status' => $channel->status->value,
        ];
    }

    /**
     * @return array{0: string, 1: Collection<int, Channel>, 2: string|null} What was asked (for messages), what matched, the platform it named.
     */
    private function matches(Team $team, mixed $selector): array
    {
        $channels = $this->connected($team);

        if (is_array($selector)) {
            $id = $selector['channel_id'] ?? $selector['id'] ?? null;

            if (is_string($id) && $id !== '') {
                return [$id, $channels->where('id', strtolower($id))->values(), null];
            }

            $platform = is_string($selector['platform'] ?? null) ? $this->platform($selector['platform']) : null;
            $term = $selector['name'] ?? $selector['handle'] ?? $selector['q'] ?? null;
            $term = is_string($term) ? trim($term) : '';

            if ($platform === null && $term === '') {
                throw self::unreadable();
            }

            $pool = $platform === null ? $channels : $channels->where('platform', $platform)->values();
            $label = trim(($selector['platform'] ?? '').' '.$term);

            return [$label, $term === '' ? $pool : $this->byText($pool, $term), $platform];
        }

        if (! is_string($selector) || trim($selector) === '') {
            throw self::unreadable();
        }

        $selector = trim($selector);

        if (Str::isUuid($selector)) {
            return [$selector, $channels->where('id', strtolower($selector))->values(), null];
        }

        $platform = $this->platform($selector);

        if ($platform !== null) {
            return [$selector, $channels->where('platform', $platform)->values(), $platform];
        }

        return [$selector, $this->byText($channels, $selector), null];
    }

    /**
     * A handle or name: exact matches win over partial ones, so "Aman" finds
     * the channel called "Aman" even when "Aman Roastery" exists too.
     *
     * @param  Collection<int, Channel>  $channels
     * @return Collection<int, Channel>
     */
    private function byText(Collection $channels, string $term): Collection
    {
        $needle = self::normalize($term);

        if ($needle === '') {
            return $channels->take(0);
        }

        $exact = $channels->filter(fn (Channel $channel) => self::normalize((string) $channel->handle) === $needle
            || self::normalize($channel->name) === $needle)->values();

        if ($exact->isNotEmpty()) {
            return $exact;
        }

        return $channels->filter(fn (Channel $channel) => str_contains(self::normalize((string) $channel->handle), $needle)
            || str_contains(self::normalize($channel->name), $needle))->values();
    }

    /**
     * The platform a word names, or null when it names none.
     */
    private function platform(string $word): ?string
    {
        $key = (string) preg_replace('/[\s\-]+/', '_', strtolower(trim($word)));
        $key = self::ALIASES[$key] ?? $key;

        foreach ($this->catalog->all() as $definition) {
            if ($definition->platform === $key || strtolower($definition->name) === strtolower(trim($word))) {
                return $definition->platform;
            }
        }

        return null;
    }

    /**
     * @return Collection<int, Channel>
     */
    private function connected(Team $team): Collection
    {
        return Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            ->orderBy('position')
            ->orderBy('created_at')
            ->get();
    }

    /**
     * @param  Collection<int, Channel>  $channels
     * @return list<array{channel_id: string, platform: string, name: string, handle: string|null, status: string}>
     */
    private static function describe(Collection $channels): array
    {
        $described = [];

        foreach ($channels->take(self::LISTED) as $channel) {
            $described[] = self::summary($channel);
        }

        return $described;
    }

    private static function normalize(string $text): string
    {
        return ltrim(mb_strtolower(trim($text)), '@');
    }

    private static function unreadable(): ToolError
    {
        return new ToolError(
            'validation_failed',
            'A channel is named by its channel_id, a platform ("instagram"), a handle or name, or {"platform": "...", "name": "..."}.',
            422,
        );
    }
}
