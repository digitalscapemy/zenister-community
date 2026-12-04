<?php

namespace App\Mcp\Tools;

use App\Actions\Inbox\UpdateThread as UpdateThreadAction;
use App\Api\ApiTime;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Inbox\ThreadStatus;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\InboxView;
use App\Mcp\Support\ToolError;
use App\Posts\ScheduleTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class UpdateThread extends ZenisterTool
{
    protected string $name = 'update_thread';

    protected string $title = 'Update an inbox conversation';

    protected string $description = 'Change a conversation of the inbox, in Zenister only (nothing is sent to the platform): mark it "done" or "open" again, assign it, or snooze it until a time. Send only what should change. `assignee`: "me" = the user, "none" = nobody, or a member\'s `id` as shown under `assignee` in list_threads. `snoozed_until` puts an open conversation away until that time (with an offset, at most a year ahead); `end_snooze: true` brings it back now. A role that only works on its own conversations can take one nobody has, give its own back, and change or snooze its own (`role_forbidden` otherwise).';

    protected string $scope = Scopes::INBOX_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'thread_id' => $schema->string()->description('The conversation, from list_threads.')->required(),
            'status' => $schema->string()->enum(array_column(ThreadStatus::cases(), 'value'))->description('"done" or "open".'),
            'assignee' => $schema->string()->description('"me", "none", or a member\'s id.'),
            'snoozed_until' => $schema->string()->description('When the conversation comes back, e.g. "2026-12-01T09:00:00+08:00".'),
            'end_snooze' => $schema->boolean()->description('true = end the snooze now.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'thread_id' => ['required', 'string'],
            'status' => ['sometimes', 'nullable', Rule::enum(ThreadStatus::class)],
            'assignee' => ['sometimes', 'nullable', 'string', 'max:20'],
            'snoozed_until' => ['sometimes', 'nullable', 'string', 'max:40', 'prohibits:end_snooze'],
            'end_snooze' => ['sometimes', 'nullable', 'boolean'],
        ]);

        $this->requireFeature($context, Feature::Inbox);
        $context->requirePermission(TeamPermission::ViewInbox, 'see the inbox');

        $status = isset($input['status']) ? ThreadStatus::from($input['status']) : null;
        $assignee = UpdateThreadAction::KEEP;
        $snooze = UpdateThreadAction::KEEP;

        if (isset($input['assignee'])) {
            $assignee = match (true) {
                $input['assignee'] === 'me' => $context->user->id,
                $input['assignee'] === 'none' => null,
                ctype_digit($input['assignee']) => (int) $input['assignee'],
                default => throw new ToolError('validation_failed', '`assignee` is "me", "none" or a member\'s id.', 422, ['field' => 'assignee']),
            };
        }

        if (isset($input['snoozed_until'])) {
            $snooze = ApiTime::parse($input['snoozed_until'])
                ?? throw new ToolError('validation_failed', 'Send `snoozed_until` with an offset, for example 2026-12-01T09:00:00+08:00.', 422, ['field' => 'snoozed_until']);
        } elseif ($input['end_snooze'] ?? false) {
            $snooze = null;
        }

        if ($status === null && $assignee === UpdateThreadAction::KEEP && $snooze === UpdateThreadAction::KEEP) {
            throw new ToolError('validation_failed', 'Say what to change: `status`, `assignee`, `snoozed_until` or `end_snooze`.', 422);
        }

        $thread = InboxView::find($context, $input['thread_id']);

        // The action decides what the user's role may change.
        $thread = app(UpdateThreadAction::class)->handle($thread, $context->user, $status, $assignee, $snooze);
        $thread->load(['channel', 'assignee']);

        $data = InboxView::thread($thread, ScheduleTime::zone($context->team));

        return $this->ok(match (true) {
            $data['snoozed_until'] !== null => "The conversation is snoozed until {$data['snoozed_until']}.",
            $data['status'] === ThreadStatus::Done->value => 'The conversation is done.',
            default => 'The conversation is open'.($data['assignee'] === null ? ', assigned to nobody.' : ", assigned to {$data['assignee']['name']}."),
        }, $data);
    }
}
