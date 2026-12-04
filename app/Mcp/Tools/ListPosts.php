<?php

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\Compact;
use App\Mcp\Support\ToolError;
use App\Posts\PostPresenter;
use App\Posts\PostQuery;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Throwable;

#[IsReadOnly]
class ListPosts extends ZenisterTool
{
    protected string $name = 'list_posts';

    protected string $title = 'List posts';

    protected string $description = 'Posts in the workspace, newest first, with their status and the status on each channel. Text is shortened; get_post has all of it. Filter by status, channel, text and dates. A post that went out on some channels and failed on others has status "partial" and is found by both "published" and "failed".';

    protected string $scope = Scopes::POSTS_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->array()->items($schema->string()->enum(PostQuery::STATUSES))
                ->description('Any of: draft, scheduled (also being published), published, failed, held (waiting for a paused or disconnected channel).'),
            'channel' => $schema->string()->description('Only posts for this channel: a channel_id, or a platform, handle or name that matches exactly one channel.'),
            'q' => $schema->string()->description('Text in the caption.'),
            'from' => $schema->string()->description('First day, "2026-12-01", in the workspace\'s timezone (a time with an offset also works).'),
            'to' => $schema->string()->description('Last day, inclusive.'),
            'limit' => $schema->integer()->description('How many to return, 1 to 50. Default 25.'),
            'cursor' => $schema->string()->description('`next_cursor` of the previous page.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable'],
            'channel' => ['sometimes', 'nullable'],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'from' => ['sometimes', 'nullable', 'string', 'max:40'],
            'to' => ['sometimes', 'nullable', 'string', 'max:40'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $access = $context->access();
        $access->authorize($access->canView());

        $timezone = ScheduleTime::zone($context->team);
        $status = $input['status'] ?? [];
        $status = array_values(array_filter(is_array($status) ? $status : explode(',', (string) $status), 'is_string'));

        if (array_diff($status, PostQuery::STATUSES) !== []) {
            throw new ToolError('validation_failed', 'status takes: '.implode(', ', PostQuery::STATUSES).'.', 422);
        }

        $filters = [
            'status' => $status,
            'channel' => isset($input['channel']) ? [app(ChannelSelector::class)->one($context->team, $input['channel'])->id] : [],
            'q' => $input['q'] ?? null,
            'from' => self::day($input['from'] ?? null, $timezone, 'from'),
            'to' => self::day($input['to'] ?? null, $timezone, 'to'),
            'timezone' => $timezone,
        ];

        $page = app(PostQuery::class)->list($context->team, $filters, (int) ($input['limit'] ?? 25), 'desc', $input['cursor'] ?? null);

        $data = array_map(
            fn (array $post) => Compact::post($post, $context->team, brief: true),
            app(PostPresenter::class)->many($page->items(), $access),
        );

        return $this->ok(count($data).' post(s)'.($page->hasMorePages() ? ', more with next_cursor.' : '.'), [
            'data' => $data,
            'next_cursor' => $page->nextCursor()?->encode(),
            'timezone' => $timezone,
        ]);
    }

    /**
     * A day in the workspace's timezone from "2026-12-01" or from an instant.
     */
    private static function day(?string $value, string $timezone, string $field): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1
                ? CarbonImmutable::createFromFormat('!Y-m-d', trim($value), $timezone)->format('Y-m-d')
                : CarbonImmutable::parse(trim($value), $timezone)->setTimezone($timezone)->format('Y-m-d');
        } catch (Throwable) {
            throw new ToolError('validation_failed', "{$field} is not a date. Use 2026-12-01.", 422);
        }
    }
}
