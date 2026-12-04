<?php

namespace App\Mcp\Admin\Tools;

use App\Mcp\Admin\AdminMcpContext;
use App\Models\Team;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListWorkspaces extends AdminTool
{
    protected string $name = 'list_workspaces';

    protected string $title = 'List workspaces';

    protected string $description = 'Every workspace, newest first, with its plan, subscription status and number of members. Search by name or slug. get_workspace has members and usage.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Part of the workspace name or slug.'),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $q = trim((string) ($input['q'] ?? ''));

        $query = Team::query()
            ->with('subscription.plan')
            ->withCount('members')
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('slug', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->latest('created_at')
            ->latest('id');

        $page = self::page($query, $request, fn (Team $team): array => self::brief($team));

        return $this->ok(count($page['data']).' workspace(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }

    /**
     * @return array<string, mixed>
     */
    public static function brief(Team $team): array
    {
        $subscription = $team->subscription;

        return [
            'id' => $team->id,
            'name' => $team->name,
            'slug' => $team->slug,
            'personal' => (bool) $team->is_personal,
            'plan' => $subscription?->plan->key,
            'subscription_status' => $subscription?->status->value,
            'members' => $team->getAttribute('members_count'),
            'created_at' => self::iso($team->created_at),
        ];
    }
}
