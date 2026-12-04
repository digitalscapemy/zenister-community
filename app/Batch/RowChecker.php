<?php

namespace App\Batch;

use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Models\BatchImport;
use App\Models\Channel;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Posts\MediaLibrary;
use App\Posts\PostQuota;
use App\Posts\PostValidator;
use App\Posts\ScheduleTime;
use App\Posts\TargetContentResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks one row of a batch: is there a day and a time that can be read,
 * do its channels exist, are its media entries links or files, and does the
 * post it would become fit every channel. That last part is the composer's
 * own preflight (App\Posts\PostValidator), run on the post the row would
 * become, so a row that is "ready" here is one SchedulePost accepts.
 *
 * Nothing is written. An issue names the grid column it belongs to in
 * `field`: text, date, time, channels, media, post_type, title or link.
 */
class RowChecker
{
    private PendingMediaLibrary $library;

    private PostValidator $validator;

    public function __construct(
        private ConnectorRegistry $registry,
        private PostQuota $quota,
        ChannelContexts $contexts,
        MediaLibrary $library,
    ) {
        $this->library = new PendingMediaLibrary($library);
        $this->validator = new PostValidator($registry, $contexts, new TargetContentResolver($this->library));
    }

    public function context(BatchImport $batch): RowContext
    {
        /** @var Collection<string, Channel> $channels */
        $channels = Channel::query()
            ->where('team_id', $batch->team_id)
            ->with(['credential', 'connectorApp'])
            ->orderBy('position')
            ->orderBy('created_at')
            ->get()
            ->keyBy('id');

        return new RowContext(
            team: $batch->team,
            timezone: ScheduleTime::zone($batch->team, $batch->timezone),
            channels: $channels,
            defaultChannelIds: $batch->defaultChannelIds(),
            mediaMap: $batch->media_map ?? [],
            now: CarbonImmutable::now(),
            channelOptions: ChannelDefaults::of($batch->defaults),
        );
    }

    /**
     * @param  array<string, mixed>  $data  See RowData.
     */
    public function check(RowContext $context, array $data): RowResult
    {
        $data = RowData::merge($data, []);
        $issues = [];

        $add = function (string $code, string $field, string $message, string $severity = 'error', ?string $channelId = null) use (&$issues): void {
            $issues[] = ['severity' => $severity, 'code' => $code, 'field' => $field, 'message' => $message, 'channel_id' => $channelId];
        };

        if (RowData::isBlank($data)) {
            $add('row_empty', 'text', 'This row is empty. Write a caption, or remove the row.');

            return new RowResult($issues);
        }

        $channels = $this->channels($context, $data, $add);
        [$at, $instant] = $this->time($context, $data, $add);
        [$media, $pending] = $this->media($context, $data, $add);

        if ($data['link'] !== '' && filter_var($data['link'], FILTER_VALIDATE_URL) === false) {
            $add('link_invalid', 'link', 'The link must be a full address, like https://example.com/page.');
        }

        $targets = [];

        foreach ($channels as $channel) {
            $targets[] = [
                'channel_id' => $channel->id,
                'post_type' => $this->postType($channel, $data['post_type'], $context->channelOptions[$channel->id]['post_type'] ?? null),
                'options' => $this->options($channel, $data, $context->channelOptions[$channel->id]['options'] ?? []),
            ];
        }

        if ($data['post_type'] !== '' && $channels !== [] && ! $this->anyHasPostType($channels, $data['post_type'])) {
            $add('post_type_not_supported', 'post_type', "None of this row's channels has a \"{$data['post_type']}\" kind of post. Leave it empty to use each channel's usual kind.");
        }

        if ($targets !== []) {
            $this->preflight($context, $data, $targets, $media, $pending, $add);
        }

        $months = [];

        if ($instant !== null && $targets !== []) {
            $months[$this->quota->period($context->team, $instant)->toDateString()] = count($targets);
        }

        return new RowResult(
            issues: self::unique($issues),
            input: [
                'text' => $data['text'],
                'media' => array_map(fn (string $id) => ['media_id' => $id], array_values(array_filter($media, RowData::isMediaId(...)))),
                'targets' => $targets,
                'timezone' => $context->timezone,
            ],
            at: $at,
            pendingLinks: array_values($pending),
            targetsByMonth: $months,
        );
    }

    /**
     * The channels the row goes to: its own, else the batch's defaults.
     *
     * @param  array<string, mixed>  $data
     * @return list<Channel>
     */
    private function channels(RowContext $context, array $data, callable $add): array
    {
        foreach ($data['unmatched_channels'] as $name) {
            $add('channel_unknown', 'channels', "No connected channel is called \"{$name}\", or more than one is. Pick the channel for this row.");
        }

        $ids = $data['channel_ids'] !== [] || $data['unmatched_channels'] !== [] ? $data['channel_ids'] : $context->defaultChannelIds;
        $channels = [];

        foreach ($ids as $id) {
            $channel = $context->channels->get($id);

            if ($channel === null) {
                $add('channel_unknown', 'channels', 'A channel on this row is no longer in this workspace. Pick another.');
            } else {
                $channels[] = $channel;
            }
        }

        if ($ids === [] && $data['unmatched_channels'] === []) {
            $add('targets_required', 'channels', 'Pick at least one channel for this row, or set default channels for the batch.');
        }

        return $channels;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: string|null, 1: CarbonImmutable|null} The wall clock time and the instant, when both day and time read.
     */
    private function time(RowContext $context, array $data, callable $add): array
    {
        $date = BatchTime::date($data['date']);
        $time = BatchTime::time($data['time']);

        if ($data['date'] === '') {
            $add('date_required', 'date', 'Set the day this post goes out.');
        } elseif ($date === null) {
            $add('date_invalid', 'date', "\"{$data['date']}\" is not a day we can read. Write it year first, like 2026-12-01.");
        }

        if ($data['time'] === '') {
            $add('time_required', 'time', 'Set the time this post goes out.');
        } elseif ($time === null) {
            $add('time_invalid', 'time', "\"{$data['time']}\" is not a time we can read. Write it like 09:00 or 9:00 am.");
        }

        if ($date === null || $time === null) {
            return [null, null];
        }

        $at = "{$date}T{$time}";

        try {
            $instant = ScheduleTime::resolve($at, $context->timezone, 'time');
        } catch (ValidationException $e) {
            $add('time_invalid', 'time', (string) (collect($e->errors())->flatten()->first() ?? 'That is not a time we can read.'));

            return [null, null];
        }

        if ($instant->isBefore($context->now->subMinute())) {
            $add('time_passed', 'date', 'That time has already passed. Pick a later one.');
        }

        return [$at, $instant];
    }

    /**
     * The row's media, in order: media IDs, with a stand-in ID for every
     * link that still has to be imported.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<string>, 1: array<string, string>} IDs, and stand-in ID => link
     */
    private function media(RowContext $context, array $data, callable $add): array
    {
        $ids = [];
        $pending = [];

        foreach ($data['media'] as $entry) {
            if (RowData::isMediaId($entry)) {
                $ids[] = mb_strtolower($entry);
            } elseif (isset($context->mediaMap[$entry])) {
                $ids[] = $context->mediaMap[$entry];
            } elseif (preg_match('#^https://[^\s/]+\.[^\s/]+#i', $entry) === 1 && filter_var($entry, FILTER_VALIDATE_URL) !== false) {
                $standIn = 'link-'.Str::uuid();
                $pending[$standIn] = $entry;
                $ids[] = $standIn;
            } elseif (str_starts_with(mb_strtolower($entry), 'http://')) {
                $add('media_invalid', 'media', 'Media links must start with https://.');
            } else {
                $add('media_invalid', 'media', '"'.Str::limit($entry, 60).'" is not a media link or a media ID.');
            }
        }

        if (count($ids) > RowData::MAX_MEDIA) {
            $add('too_many_media', 'media', 'A post can have at most '.RowData::MAX_MEDIA.' media files.');
        }

        return [$ids, $pending];
    }

    /**
     * Run the composer's preflight on the post this row would become.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{channel_id: string, post_type: string, options: array<string, mixed>}>  $targets
     * @param  list<string>  $media
     * @param  array<string, string>  $pending
     */
    private function preflight(RowContext $context, array $data, array $targets, array $media, array $pending, callable $add): void
    {
        $post = new Post(['team_id' => $context->team->id, 'body' => $data['text'] === '' ? null : $data['text']]);
        $post->id = (string) Str::uuid();

        $post->setRelation('targets', new EloquentCollection(array_map(function (array $input) use ($context, $post) {
            /** @var Channel $channel */
            $channel = $context->channels->get($input['channel_id']);

            $target = new PostTarget([
                'team_id' => $context->team->id,
                'post_id' => $post->id,
                'channel_id' => $channel->id,
                'platform' => $channel->platform,
                'post_type' => $input['post_type'],
                'options' => $input['options'] === [] ? null : $input['options'],
            ]);
            $target->id = (string) Str::uuid();
            $target->setRelation('channel', $channel);

            return $target;
        }, $targets)));

        $post->setRelation('media', new EloquentCollection(array_map(fn (string $id, int $position) => new PostMedia([
            'team_id' => $context->team->id,
            'post_id' => $post->id,
            'media_id' => $id,
            'part' => 0,
            'position' => $position,
        ]), $media, array_keys($media))));

        $this->library->expect($pending);

        try {
            $report = $this->validator->validate($post);
        } finally {
            $this->library->expect([]);
        }

        foreach ($report->issues() as $issue) {
            $add($issue['code'], self::column($issue['field']), $issue['message'], $issue['severity'], $issue['channel_id']);
        }
    }

    /**
     * The kind of post for a channel: the row's own when the channel has
     * it, else the batch's default for the channel, else the channel's usual kind.
     */
    private function postType(Channel $channel, string $wanted, ?string $default = null): string
    {
        if (! $this->registry->has($channel->platform)) {
            return 'feed';
        }

        $manifest = $this->registry->get($channel->platform)->manifest();

        if ($wanted !== '' && $manifest->postType($wanted) !== null) {
            return $wanted;
        }

        if ($default !== null && $manifest->postType($default) !== null) {
            return $default;
        }

        return $manifest->postTypes[0]->key ?? 'feed';
    }

    /**
     * @param  list<Channel>  $channels
     */
    private function anyHasPostType(array $channels, string $wanted): bool
    {
        foreach ($channels as $channel) {
            if ($this->registry->has($channel->platform) && $this->registry->get($channel->platform)->manifest()->postType($wanted) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The platform options of a row for one channel: the batch's defaults
     * for the channel (a board, a privacy), with the row's own title and
     * link on top, for a channel whose platform asks for them.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function options(Channel $channel, array $data, array $defaults = []): array
    {
        if (! $this->registry->has($channel->platform)) {
            return [];
        }

        $options = [];

        foreach ($this->registry->get($channel->platform)->manifest()->options as $field) {
            if (array_key_exists($field->name, $defaults)) {
                $options[$field->name] = $defaults[$field->name];
            }

            if (in_array($field->name, ['title', 'link'], true) && $data[$field->name] !== '') {
                $options[$field->name] = $data[$field->name];
            }
        }

        return $options;
    }

    /**
     * The grid column an issue of the preflight belongs to.
     */
    private static function column(string $field): string
    {
        return match (true) {
            $field === 'options.title' => 'title',
            $field === 'options.link' => 'link',
            $field === 'post_type' => 'post_type',
            str_starts_with($field, 'media') => 'media',
            str_starts_with($field, 'text'), str_starts_with($field, 'chain') => 'text',
            default => 'channels',
        };
    }

    /**
     * The same sentence about the same column is said once.
     *
     * @param  list<array{severity: string, code: string, field: string, message: string, channel_id: string|null}>  $issues
     * @return list<array{severity: string, code: string, field: string, message: string, channel_id: string|null}>
     */
    private static function unique(array $issues): array
    {
        $seen = [];
        $unique = [];

        foreach ($issues as $issue) {
            $key = $issue['field'].'|'.$issue['message'];

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $issue;
            }
        }

        return $unique;
    }
}
