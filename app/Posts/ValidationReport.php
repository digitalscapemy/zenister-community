<?php

namespace App\Posts;

/**
 * What is wrong with a post, channel by channel, and each channel's limits.
 * Nothing is ever cut to fit: a post that does not fit is reported here and
 * cannot be scheduled until it does.
 *
 * An issue: `target_id`, `channel_id` (both null for a problem with the
 * post as a whole), `severity` (error = blocks scheduling, warning = does
 * not), `code`, `field` (text, media, media.N, chain, chain.N.text,
 * chain.N.media, channel, post_type, targets), `message`, and `limit` +
 * `actual` when the problem is a number.
 */
final class ValidationReport
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    /** @var list<array{target_id: string|null, channel_id: string|null, severity: string, code: string, field: string, message: string, limit: int|null, actual: int|null}> */
    private array $issues = [];

    /** @var array<string, array<string, mixed>> */
    private array $channels = [];

    public function add(
        ?string $targetId,
        ?string $channelId,
        string $code,
        string $message,
        string $field,
        string $severity = self::ERROR,
        ?int $limit = null,
        ?int $actual = null,
    ): void {
        $this->issues[] = [
            'target_id' => $targetId,
            'channel_id' => $channelId,
            'severity' => $severity,
            'code' => $code,
            'field' => $field,
            'message' => $message,
            'limit' => $limit,
            'actual' => $actual,
        ];
    }

    /**
     * @param  array<string, mixed>  $channel
     */
    public function channel(string $targetId, array $channel): void
    {
        $this->channels[$targetId] = $channel;
    }

    public function valid(): bool
    {
        return $this->errors() === [];
    }

    /**
     * @return list<array{target_id: string|null, channel_id: string|null, severity: string, code: string, field: string, message: string, limit: int|null, actual: int|null}>
     */
    public function issues(): array
    {
        return $this->issues;
    }

    /**
     * @return list<array{target_id: string|null, channel_id: string|null, severity: string, code: string, field: string, message: string, limit: int|null, actual: int|null}>
     */
    public function errors(?string $targetId = null): array
    {
        return array_values(array_filter(
            $this->issues,
            fn (array $issue) => $issue['severity'] === self::ERROR && ($targetId === null || $issue['target_id'] === $targetId),
        ));
    }

    public function hasErrorsFor(string $targetId): bool
    {
        return $this->errors($targetId) !== [];
    }

    /**
     * One sentence for a toast.
     */
    public function summary(): string
    {
        $errors = $this->errors();

        return match (count($errors)) {
            0 => 'This post is ready.',
            1 => $errors[0]['message'],
            default => count($errors).' things need fixing before this post can go out.',
        };
    }

    /**
     * @return array{valid: bool, issues: list<array<string, mixed>>, channels: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        $channels = [];

        foreach ($this->channels as $targetId => $channel) {
            $channels[] = [
                ...$channel,
                'issues' => array_values(array_filter($this->issues, fn (array $issue) => $issue['target_id'] === $targetId)),
            ];
        }

        return [
            'valid' => $this->valid(),
            'issues' => $this->issues,
            'channels' => $channels,
        ];
    }
}
