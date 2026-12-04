<?php

namespace App\Mcp\Admin\Tools;

use App\Mcp\Admin\AdminMcpContext;
use App\Models\AuditLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListAuditLogs extends AdminTool
{
    protected string $name = 'list_audit_logs';

    protected string $title = 'List audit log entries';

    protected string $description = 'The audit log, newest first: who did what, to what, when. Filter by action prefix ("admin." for everything staff did, "admin.user." for account changes, "mcp." for connected apps, "billing."), by the user who acted, by workspace, and by time. Secret values are never stored in the log.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->description('Only actions starting with this, for example "admin.coupon." or "admin.user.suspended".'),
            'user_id' => $schema->integer()->description('Only entries made by this user (the actor).'),
            'workspace_id' => $schema->integer()->description('Only entries about this workspace.'),
            'since' => $schema->string()->description('Only entries from this moment on, ISO 8601.'),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'action' => ['sometimes', 'nullable', 'string', 'max:120'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'workspace_id' => ['sometimes', 'nullable', 'integer'],
            'since' => ['sometimes', 'nullable', 'string', 'max:40'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $since = self::time($input['since'] ?? null, 'since');

        $query = AuditLog::query()
            ->with('actor:id,name,email')
            ->when(filled($input['action'] ?? null), fn ($query) => $query->where('action', 'like', addcslashes((string) $input['action'], '%_\\').'%'))
            ->when(isset($input['user_id']), fn ($query) => $query->where('actor_id', (int) $input['user_id']))
            ->when(isset($input['workspace_id']), fn ($query) => $query->where('team_id', (int) $input['workspace_id']))
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->latest('created_at')
            ->latest('id');

        $page = self::page($query, $request, fn (AuditLog $entry): array => [
            'id' => $entry->id,
            'at' => self::iso($entry->created_at),
            'action' => $entry->action,
            'actor_type' => $entry->actor_type->value,
            'actor' => $entry->actor === null ? null : ['id' => $entry->actor->id, 'name' => $entry->actor->name, 'email' => $entry->actor->email],
            'via' => $entry->via_name,
            'workspace_id' => $entry->team_id,
            'subject' => $entry->subject_type === null ? null : ['type' => $entry->subject_type, 'id' => $entry->subject_id],
            'summary' => $entry->summary,
            'changes' => $entry->changes,
            'ip' => $entry->ip,
        ]);

        return $this->ok(count($page['data']).' entr'.(count($page['data']) === 1 ? 'y' : 'ies').($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }
}
