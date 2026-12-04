<?php

namespace App\Mcp\Support;

use App\Enums\MediaStatus;
use App\Media\MediaFailure;
use App\Models\Channel;
use App\Models\Media;
use App\Models\Team;
use App\Posts\ScheduleTime;
use App\Posts\ValidationReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What tools answer with: the app's own presenters, cut down to what an
 * agent needs to decide its next step (IDs, statuses, times, and problems
 * in plain sentences). No signed file addresses, no UI flags.
 */
final class Compact
{
    /** How much of a caption a list shows. */
    public const EXCERPT = 240;

    /**
     * @param  array<string, mixed>  $post  As App\Posts\PostPresenter gives it.
     * @return array<string, mixed>
     */
    public static function post(array $post, Team $team, bool $brief = false): array
    {
        $timezone = ScheduleTime::zone($team, is_string($post['schedule']['timezone'] ?? null) ? $post['schedule']['timezone'] : null);
        $text = (string) ($post['text'] ?? '');

        $data = [
            'id' => $post['id'],
            'status' => $post['status'],
            'text' => $brief ? Str::limit($text, self::EXCERPT) : $text,
            'scheduled_at' => $post['scheduled_at'],
            'local_time' => self::local($post['scheduled_at'], $timezone),
            'timezone' => $timezone,
            'published_at' => $post['published_at'],
            'author' => $post['author']['name'] ?? null,
            'targets' => array_map(fn (array $target) => self::target($target, $timezone, $brief), $post['targets']),
        ];

        if ($post['held']) {
            $data['held'] = true;
        }

        if ($brief) {
            $data['media_count'] = count($post['media']);

            return $data;
        }

        $data['media_ids'] = array_column($post['media'], 'media_id');

        if ($post['chain'] !== []) {
            $data['thread'] = array_map(fn (array $part) => [
                'text' => $part['text'],
                'media_ids' => array_column($part['media'], 'media_id'),
            ], $post['chain']);
        }

        // Only what is open right now, so the agent does not try the rest.
        $data['allowed_actions'] = array_keys(array_filter($post['can']));
        $data['revision'] = $post['revision'];

        return $data;
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private static function target(array $target, string $timezone, bool $brief): array
    {
        $data = [
            'target_id' => $target['id'],
            'channel_id' => $target['channel_id'],
            'channel' => $target['channel']['name'],
            'platform' => $target['platform'],
            'status' => $target['status'],
        ];

        if ($target['error'] !== null) {
            $data['error'] = array_filter([
                'class' => $target['error']['class'],
                'code' => $target['error']['code'],
                'message' => $target['error']['message'],
                'platform_message' => $target['error']['platform_message'],
            ], fn ($value) => $value !== null);
        }

        if ($target['hold'] !== null) {
            $data['hold'] = ['reason' => $target['hold']['reason'], 'message' => $target['hold']['message']];
        }

        if ($brief) {
            return $data;
        }

        if ($target['has_time_override'] || $target['scheduled_at'] !== null) {
            $data['scheduled_at'] = $target['scheduled_at'];
            $data['local_time'] = self::local($target['scheduled_at'], $timezone);
        }

        foreach (['published_at', 'permalink', 'next_attempt_at'] as $key) {
            if ($target[$key] !== null) {
                $data[$key] = $target[$key];
            }
        }

        if ($target['text'] !== null) {
            $data['text'] = $target['text'];
        }

        $options = (array) $target['options'];

        if ($options !== []) {
            $data['options'] = $options;
        }

        if ($target['can']['retry']) {
            $data['can_retry'] = true;
        }

        return $data;
    }

    /**
     * @return array{valid: bool, issues: list<array<string, mixed>>, channels: list<array<string, mixed>>}
     */
    public static function validation(ValidationReport $report): array
    {
        $full = $report->toArray();

        return [
            'valid' => $full['valid'],
            'issues' => array_map(fn (array $issue) => array_filter([
                'severity' => $issue['severity'],
                'code' => $issue['code'],
                'message' => $issue['message'],
                'channel_id' => $issue['channel_id'],
                'field' => $issue['field'],
                'limit' => $issue['limit'],
                'actual' => $issue['actual'],
            ], fn ($value) => $value !== null), $full['issues']),
            'channels' => array_map(fn (array $channel) => [
                'channel_id' => $channel['channel_id'],
                'platform' => $channel['platform'],
                'publishable' => $channel['publishable'],
                'text_length' => $channel['text_length'],
                'text_max' => $channel['limits']['text_max'] ?? null,
                'media_max' => $channel['limits']['media_max'] ?? null,
            ], $full['channels']),
        ];
    }

    /**
     * One sentence about a validation report.
     */
    public static function validationSummary(ValidationReport $report): string
    {
        $errors = $report->errors();
        $warnings = count($report->issues()) - count($errors);

        if ($errors === []) {
            return $warnings === 0 ? 'The post fits every channel.' : "The post fits every channel, with {$warnings} warning(s).";
        }

        return count($errors) === 1
            ? "1 problem: {$errors[0]['message']}"
            : count($errors).' problems. First: '.$errors[0]['message'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function channel(Channel $channel, ?string $platformName = null, ?bool $canPublish = null): array
    {
        return array_filter([
            ...ChannelSelector::summary($channel),
            'platform_name' => $platformName,
            'status_label' => $channel->status->label(),
            'status_reason' => $channel->status_reason,
            'can_publish' => $canPublish,
            'profile_url' => $channel->profile_url,
            'last_health_check_at' => $channel->last_health_check_at?->toIso8601String(),
            'last_health_error' => $channel->last_health_error,
            'last_published_at' => $channel->last_published_at?->toIso8601String(),
        ], fn ($value) => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function media(Media $media): array
    {
        return array_filter([
            'id' => $media->id,
            'status' => $media->status->value,
            'kind' => $media->kind,
            'filename' => $media->original_name,
            'content_type' => $media->mime,
            'size_bytes' => $media->size_bytes,
            'width' => $media->width,
            'height' => $media->height,
            'duration_ms' => $media->duration_ms,
            'alt_text' => $media->alt_text,
            'error' => $media->status === MediaStatus::Failed ? [
                'code' => (string) $media->error_code,
                'message' => MediaFailure::message((string) $media->error_code),
            ] : null,
            'created_at' => $media->created_at?->toIso8601String(),
        ], fn ($value) => $value !== null);
    }

    /**
     * An instant as wall clock time with its offset in a timezone
     * ("2026-12-01T09:00:00+08:00"), or null.
     */
    public static function local(?string $instant, string $timezone): ?string
    {
        return $instant === null ? null : CarbonImmutable::parse($instant)->setTimezone($timezone)->toIso8601String();
    }
}
