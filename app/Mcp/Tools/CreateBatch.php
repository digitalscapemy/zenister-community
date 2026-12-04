<?php

namespace App\Mcp\Tools;

use App\Actions\Batch\CreateBatch as CreateBatchAction;
use App\Actions\Batch\ScheduleBatch as ScheduleBatchAction;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\BatchSummary;
use App\Mcp\Support\ChannelSelector;
use App\Models\BatchImport;
use App\Models\Channel;
use App\Posts\ScheduleTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class CreateBatch extends ZenisterTool
{
    /** Rows one call may carry. A larger batch is a CSV for the user to import in Zenister. */
    public const MAX_ROWS = 200;

    protected string $name = 'create_batch';

    protected string $title = 'Create batch';

    protected string $description = 'Write many posts at once, one per row. Every row is checked against its channels and the answer says how many are ready and what is wrong with the others (`problem_rows`). Nothing is scheduled by this call unless `schedule` is true: without it this is a dry run the user can look at in Zenister (Batch). Rows without a time, or with something wrong, are never scheduled. Scheduling needs the editor role or higher.';

    protected string $scope = Scopes::POSTS_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'rows' => $schema->array()->items($schema->object([
                'text' => $schema->string()->description('What the post says.'),
                'scheduled_at' => $schema->string()->description('When to publish: with an offset ("2026-12-01T09:00:00+08:00"), or wall clock time in `timezone` ("2026-12-01T09:00").'),
                'channels' => $schema->array()->items($schema->string())->description('Where this row goes: channel_ids, or selectors that each match exactly one channel. Default: the batch\'s `channels`.'),
                'media_ids' => $schema->array()->items($schema->string())->description('Files of the media library.'),
                'media_urls' => $schema->array()->items($schema->string())->description('Public https addresses of files; imported when the batch is scheduled.'),
                'title' => $schema->string()->description('For channels that take a title.'),
                'link' => $schema->string()->description('For channels that take a link.'),
            ]))->description('1 to '.self::MAX_ROWS.' rows.')->required(),
            'channels' => $schema->array()->items($schema->string())->description('Where rows go that name no channel.'),
            'timezone' => $schema->string()->description('IANA timezone the rows\' times are read in. Default: the workspace\'s.'),
            'name' => $schema->string()->description('A name for the batch.'),
            'schedule' => $schema->boolean()->description('true = schedule the rows that are ready right away. Default false: check only.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'rows.*' => ['array'],
            'rows.*.text' => ['sometimes', 'nullable', 'string'],
            'rows.*.scheduled_at' => ['sometimes', 'nullable', 'string', 'max:40'],
            'rows.*.channels' => ['sometimes', 'nullable', 'array', 'max:50'],
            'rows.*.media_ids' => ['sometimes', 'nullable', 'array', 'max:20'],
            'rows.*.media_ids.*' => ['uuid'],
            'rows.*.media_urls' => ['sometimes', 'nullable', 'array', 'max:20'],
            'rows.*.media_urls.*' => ['string', 'max:2000'],
            'rows.*.title' => ['sometimes', 'nullable', 'string', 'max:500'],
            'rows.*.link' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'channels' => ['sometimes', 'nullable', 'array', 'max:50'],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'schedule' => ['sometimes', 'boolean'],
        ]);

        $timezone = ScheduleTime::zone($context->team, $input['timezone'] ?? null);
        $selector = app(ChannelSelector::class);

        // An unclear channel refuses the whole call: nothing is written (docs/API.md section 6.4).
        $ids = fn (?array $selectors): array => array_map(fn (Channel $channel) => $channel->id, $selector->many($context->team, array_values($selectors ?? [])));

        $rows = [];

        foreach (array_values($input['rows']) as $row) {
            $data = [
                'text' => $row['text'] ?? '',
                'title' => $row['title'] ?? '',
                'link' => $row['link'] ?? '',
                'media' => [...array_values($row['media_ids'] ?? []), ...array_values($row['media_urls'] ?? [])],
            ];

            if (isset($row['scheduled_at'])) {
                $at = ScheduleTime::resolve($row['scheduled_at'], $timezone, 'scheduled_at')->setTimezone($timezone);
                $data['date'] = $at->format('Y-m-d');
                $data['time'] = $at->format('H:i');
            }

            if (($row['channels'] ?? []) !== []) {
                $data['channel_ids'] = $ids($row['channels']);
            }

            $rows[] = $data;
        }

        $batch = app(CreateBatchAction::class)->handle($context->user, $context->team, [
            'name' => $input['name'] ?? null,
            'source' => 'grid',
            'rows' => $rows,
            'timezone' => $timezone,
            'channel_ids' => $ids($input['channels'] ?? null),
        ])['batch'];

        $batch->setRelation('team', $context->team);

        $scheduled = false;

        if (($input['schedule'] ?? false) === true && $batch->valid_rows > 0) {
            /** @var BatchImport $batch */
            $batch = app(ScheduleBatchAction::class)->handle($context->user, $batch);
            $scheduled = true;
        }

        $data = BatchSummary::present($context, $batch);
        $counts = $data['counts'];

        return $this->ok(match (true) {
            $scheduled => "Scheduling {$counts['queued']} row(s) in the background; {$counts['invalid']} need fixing. Call get_batch to follow it.",
            default => "Checked {$counts['total']} row(s): {$counts['valid']} ready, {$counts['invalid']} need fixing. Nothing is scheduled yet; call schedule_batch when the user agrees.",
        }, $data);
    }
}
