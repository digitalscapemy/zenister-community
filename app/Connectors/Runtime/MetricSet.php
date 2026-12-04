<?php

namespace App\Connectors\Runtime;

/**
 * The uniform metrics of one channel day or one post. Null = the platform
 * does not report it (never 0).
 */
final readonly class MetricSet
{
    /**
     * @param  array<string, int>  $breakdown  The parts of engagement (likes, comments, shares, saves) and platform specific numbers.
     */
    public function __construct(
        public ?int $impressions = null,
        public ?int $reach = null,
        public ?int $engagement = null,
        public ?int $clicks = null,
        public ?int $videoViews = null,
        public array $breakdown = [],
    ) {}

    /**
     * Build a set from what a platform gave. Engagement is the platform's
     * own total when it has one, else the sum of the parts it reported.
     *
     * @param  array<string, int|null>  $parts  likes, comments, shares, saves (null = not reported).
     * @param  array<string, int|null>  $extra  Other numbers worth keeping, not part of engagement.
     */
    public static function of(?int $impressions = null, ?int $reach = null, ?int $clicks = null, array $parts = [], ?int $engagement = null, ?int $videoViews = null, array $extra = []): self
    {
        $known = array_filter($parts, fn (?int $value) => $value !== null);

        return new self(
            impressions: $impressions,
            reach: $reach,
            engagement: $engagement ?? ($known === [] ? null : (int) array_sum($known)),
            clicks: $clicks,
            videoViews: $videoViews,
            breakdown: [...$known, ...array_filter($extra, fn (?int $value) => $value !== null)],
        );
    }

    public function isEmpty(): bool
    {
        return $this->impressions === null && $this->reach === null && $this->engagement === null
            && $this->clicks === null && $this->videoViews === null && $this->breakdown === [];
    }

    public function get(string $metric): ?int
    {
        return match ($metric) {
            'impressions' => $this->impressions,
            'reach' => $this->reach,
            'engagement' => $this->engagement,
            'clicks' => $this->clicks,
            'video_views' => $this->videoViews,
            default => null,
        };
    }

    /**
     * @return array{impressions: int|null, reach: int|null, engagement: int|null, clicks: int|null, video_views: int|null}
     */
    public function toArray(): array
    {
        return [
            'impressions' => $this->impressions,
            'reach' => $this->reach,
            'engagement' => $this->engagement,
            'clicks' => $this->clicks,
            'video_views' => $this->videoViews,
        ];
    }
}
