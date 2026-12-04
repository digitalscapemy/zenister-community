<?php

namespace App\Mcp\Admin\Tools;

use App\Actions\Admin\SuspendUser as SuspendUserAction;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class SuspendUser extends AdminTool
{
    protected string $name = 'suspend_user';

    protected string $title = 'Suspend user';

    protected string $description = 'Bar an account from signing in: they are signed out everywhere at once. Their workspaces and scheduled posts are not touched. Lifted with unsuspend_user. You cannot suspend your own account. Ask the user first, then call with confirm: true.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->integer()->description('The account to suspend.')->required(),
            'reason' => $schema->string()->description('Internal note, not shown to the person. Up to 1000 characters.'),
            ...self::confirmSchema($schema, 'suspend this account'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'user_id' => ['required', 'integer'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'confirm' => ['sometimes'],
        ]);

        $user = AdminLookup::user($input['user_id']);

        if ($user->is($context->user)) {
            throw new ToolError('refused', 'You cannot suspend your own account.', 422);
        }

        if ($user->isSuspended()) {
            return $this->ok("{$user->email} is already suspended.", ['id' => $user->id, 'status' => $user->status->value, 'changed' => false]);
        }

        self::requireConfirm($request, "suspend {$user->email}");

        app(SuspendUserAction::class)->handle($user, $input['reason'] ?? null, $context->user);

        return $this->ok("{$user->email} is suspended and signed out everywhere.", ['id' => $user->id, 'status' => $user->fresh()?->status->value, 'changed' => true]);
    }
}
