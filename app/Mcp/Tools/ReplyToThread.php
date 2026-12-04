<?php

namespace App\Mcp\Tools;

use App\Actions\Inbox\ReplyToThread as ReplyToThreadAction;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\InboxView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class ReplyToThread extends ZenisterTool
{
    protected string $name = 'reply_to_thread';

    protected string $title = 'Reply in the inbox';

    protected string $description = 'Answer a conversation on its platform, as the workspace\'s channel: a real person receives it and it cannot be taken back from here. Only send what the user asked you to send, in their words or with their approval of yours. The reply comes back as "sending"; call get_thread_messages to see whether it was sent. Fails when the platform does not allow a reply (`capability_not_supported`, `reply_window_closed`, `channel_reconnect_required`). Needs a role that may reply in the inbox.';

    protected string $scope = Scopes::INBOX_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'thread_id' => $schema->string()->description('The conversation, from list_threads.')->required(),
            'text' => $schema->string()->description('The reply, as it will be sent.')->required(),
            'message_id' => $schema->string()->description('The message to answer, from get_thread_messages: on a comment conversation this puts the reply under that comment (a reply to a reply). Default: the newest message from the other side.'),
            'mark_done' => $schema->boolean()->description('true = also mark the conversation as done. Default false.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'thread_id' => ['required', 'string'],
            'text' => ['required', 'string', 'max:10000'],
            'message_id' => ['sometimes', 'nullable', 'string'],
            'mark_done' => ['sometimes', 'nullable', 'boolean'],
        ]);

        $this->requireFeature($context, Feature::Inbox);
        $context->requirePermission(TeamPermission::ReplyInbox, 'reply in the inbox');

        $thread = InboxView::find($context, $input['thread_id']);

        $action = app(ReplyToThreadAction::class);
        $answering = isset($input['message_id']) ? $action->answerable($thread, $input['message_id']) : null;

        $message = $action->handle($thread, $input['text'], $context->user, (bool) ($input['mark_done'] ?? false), null, 'mcp', $answering);

        // The job may have run already: answer with what is true now.
        $data = InboxView::message($thread, $message->refresh()->setRelation('sender', $context->user));

        return $this->ok(match ($data['status']) {
            'sent' => 'The reply was sent.',
            'failed' => 'The reply could not be sent: see `error`.',
            default => 'The reply is being sent. Call get_thread_messages to see the result.',
        }, ['thread_id' => $thread->id, 'message' => $data]);
    }
}
