<?php

namespace App\Mcp\Admin\Tools;

use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\SocialIdentity;
use App\Models\Team;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetUser extends AdminTool
{
    protected string $name = 'get_user';

    protected string $title = 'Get user';

    protected string $description = 'One account: status (and why it was suspended), superadmin or not, two-factor, how they sign in, and every workspace they are in with their role there. Give user_id or email.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->integer()->description('The user\'s id.'),
            'email' => $schema->string()->description('Or their email address.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'email' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $user = AdminLookup::user($input['user_id'] ?? null, $input['email'] ?? null);
        $user->loadCount('teams');

        $workspaces = $user->teams()->orderBy('teams.name')->get()->map(function (Team $team) use ($user): array {
            $role = $user->teamRole($team);

            return ['id' => $team->id, 'name' => $team->name, 'role' => $role?->value, 'personal' => (bool) $team->is_personal];
        })->values()->all();

        return $this->ok("{$user->email}: {$user->status->value}, in ".count($workspaces).' workspace(s).', [
            ...ListUsers::brief($user),
            'status_reason' => $user->status_reason,
            'has_password' => $user->hasPassword(),
            'sign_in_providers' => $user->socialIdentities()->get()->map(fn (SocialIdentity $identity) => $identity->provider->value)->values()->all(),
            'can_open_admin' => $user->canAccessAdmin(),
            'workspaces' => $workspaces,
            'updated_at' => self::iso($user->updated_at),
            // Zenister does not record the time of the last sign-in.
            'last_sign_in_at' => null,
        ]);
    }
}
