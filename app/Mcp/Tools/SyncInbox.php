<?php

namespace App\Mcp\Tools;

use App\Actions\Inbox\RefreshInbox;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Inbox\InboxRefreshTooSoon;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\ChannelSelector;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
class SyncInbox extends ZenisterTool
{
    protected string $name = 'sync_inbox';

    protected string $title = 'Refresh the inbox';

    protected string $description = 'Ask the platforms for new comments, messages, reviews and mentions now, instead of waiting for the next automatic pull (about every minute). The pulls run in the background: call list_threads again after 10 to 20 seconds to see what came in. Once per workspace every 30 seconds; `rate_limited` says how long to wait (`retry_after`). Only when the user wants the latest, not before every list_threads.';

    protected string $scope = Scopes::INBOX_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel' => $schema->string()->description('Only this channel: a channel_id, or a platform, handle or name that matches exactly one channel. Default: every channel.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'channel' => ['sometimes', 'nullable'],
        ]);

        $this->requireFeature($context, Feature::Inbox);
        $context->requirePermission(TeamPermission::ViewInbox, 'see the inbox');

        $channel = isset($input['channel']) ? app(ChannelSelector::class)->one($context->team, $input['channel']) : null;

        try {
            $queued = app(RefreshInbox::class)->handle($context->team, $channel);
        } catch (InboxRefreshTooSoon $e) {
            throw new ToolError('rate_limited', $e->getMessage(), 429, ['retry_after' => $e->retryAfter]);
        }

        $summary = $queued === 0
            ? 'Nothing to refresh: no connected channel here has an inbox that can be pulled.'
            : "{$queued} pull(s) queued. Call list_threads again in 10 to 20 seconds.";

        return $this->ok($summary, [
            'queued' => $queued,
            'channel_id' => $channel?->id,
        ]);
    }
}
