<?php

namespace App\Mcp\Admin\Tools;

use App\Enums\AdminRole;
use App\Enums\UserStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListUsers extends AdminTool
{
    protected string $name = 'list_users';

    protected string $title = 'List users';

    protected string $description = 'Every account on Zenister, newest first. Search by email or name; filter suspended accounts or superadmins. get_user has an account\'s workspaces and roles.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Part of the email address or the name.'),
            'suspended' => $schema->boolean()->description('true: only suspended accounts; false: only active ones.'),
            'superadmin' => $schema->boolean()->description('true: only superadmins; false: everyone else.'),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'suspended' => ['sometimes', 'nullable', 'boolean'],
            'superadmin' => ['sometimes', 'nullable', 'boolean'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $q = trim((string) ($input['q'] ?? ''));

        $query = User::query()
            ->withCount('teams')
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('email', 'like', '%'.addcslashes(strtolower($q), '%_\\').'%')
                ->orWhere('name', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->when(isset($input['suspended']), fn ($query) => (bool) $input['suspended']
                ? $query->where('status', UserStatus::Suspended->value)
                : $query->where('status', '!=', UserStatus::Suspended->value))
            ->when(isset($input['superadmin']), fn ($query) => (bool) $input['superadmin']
                ? $query->where('admin_role', AdminRole::Superadmin->value)
                : $query->where(fn ($inner) => $inner->whereNull('admin_role')->orWhere('admin_role', '!=', AdminRole::Superadmin->value)))
            ->latest('created_at')
            ->latest('id');

        $page = self::page($query, $request, fn (User $user): array => self::brief($user));

        return $this->ok(count($page['data']).' user(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }

    /**
     * @return array<string, mixed>
     */
    public static function brief(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified' => $user->email_verified_at !== null,
            'status' => $user->status->value,
            'superadmin' => $user->isSuperadmin(),
            'two_factor' => $user->two_factor_confirmed_at !== null,
            'workspaces' => $user->getAttribute('teams_count'),
            'created_at' => self::iso($user->created_at),
        ];
    }
}
