<?php

namespace App\Mcp\Admin\Tools;

use App\Actions\Admin\SuspendUser as SuspendUserAction;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
class UnsuspendUser extends AdminTool
{
    protected string $name = 'unsuspend_user';

    protected string $title = 'Lift suspension';

    protected string $description = 'Let a suspended account sign in again.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'user_id' => $schema->integer()->description('The suspended account.')->required(),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate(['user_id' => ['required', 'integer']]);

        $user = AdminLookup::user($input['user_id']);

        if (! $user->isSuspended()) {
            return $this->ok("{$user->email} is not suspended.", ['id' => $user->id, 'status' => $user->status->value, 'changed' => false]);
        }

        app(SuspendUserAction::class)->unsuspend($user, $context->user);

        return $this->ok("{$user->email} can sign in again.", ['id' => $user->id, 'status' => $user->fresh()?->status->value, 'changed' => true]);
    }
}
