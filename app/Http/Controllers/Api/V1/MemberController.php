<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Members\MemberAdmin;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Enums\TeamRole;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * Who is in the workspace (docs/API.md section 4.2): read the members,
 * give one another role, remove one. Invitations are in InviteController.
 *
 * The rules are those of the Workspaces screen (App\Api\Members\MemberAdmin).
 * Members are real: a test key reads them and never changes them.
 */
class MemberController extends ApiController
{
    /**
     * E03 · `GET /members`. Sort: `name` (default), `-joined_at`.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'role' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string', 'in:name,-joined_at'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $roles = Input::oneOf('role', $query['role'] ?? null, array_column(TeamRole::cases(), 'value'));
        $sort = $query['sort'] ?? 'name';

        $members = $this->members($context->team->id)
            ->when($roles !== [], fn ($members) => $members->whereIn('team_members.role', $roles));

        [$rows, $next] = CursorPaginator::paginate(
            $members,
            $sort === 'name' ? 'users.name' : 'team_members.created_at',
            'team_members.id',
            $sort !== 'name',
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "members|{$context->team->id}|{$sort}|".implode(',', $roles),
            fn (Membership $member) => $sort === 'name' ? (string) $member->getAttribute('member_name') : $member->getRawOriginal('created_at'),
            fn (Membership $member) => $member->id,
        );

        return $this->page(array_values($rows->map(fn (Membership $member) => self::present($member))->all()), $next);
    }

    /**
     * `PATCH /members/{member_id}`: give a member another role. Never
     * `owner`, never above the role of the key's own member, and never
     * the owner's.
     */
    public function update(Request $request, MemberAdmin $admin): JsonResponse
    {
        $body = Input::body($request, ['role' => true]);

        $input = Validator::make($body, [
            'role' => ['required', 'string', 'in:'.implode(',', array_column(TeamRole::cases(), 'value'))],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('change a member: members are real');

        $admin->changeRole($context->team, $context->actor, $this->member($request), TeamRole::from($input['role']));

        return response()->json(self::present($this->member($request)));
    }

    /**
     * `DELETE /members/{member_id}`: take a member out of the workspace.
     * Their API keys and connected apps stop working at once.
     */
    public function destroy(Request $request, MemberAdmin $admin): Response
    {
        Input::query($request, []);

        $context = $this->context($request);
        $context->requireLive('remove a member: members are real');

        $admin->remove($context->team, $context->actor, $this->member($request));

        return response()->noContent();
    }

    /**
     * The Member object. Expects the row as `members()` selects it.
     *
     * @return array<string, mixed>
     */
    public static function present(Membership $member): array
    {
        return [
            'id' => PublicId::encode(PublicId::MEMBER, $member->user_id),
            'name' => $member->getAttribute('member_name'),
            'email' => $member->getAttribute('member_email'),
            'role' => $member->role->value,
            // Null = every channel. Sets do not exist yet.
            'sets' => null,
            'joined_at' => ApiTime::format($member->created_at),
            // Not tracked yet.
            'last_active_at' => null,
        ];
    }

    /**
     * @return Builder<Membership>
     */
    private function members(int $teamId): Builder
    {
        return Membership::query()
            ->join('users', 'users.id', '=', 'team_members.user_id')
            ->where('team_members.team_id', $teamId)
            ->select(['team_members.*', 'users.name as member_name', 'users.email as member_email']);
    }

    /**
     * The member in the path, looked up inside the key's workspace.
     */
    private function member(Request $request): Membership
    {
        $id = PublicId::int(PublicId::MEMBER, $request->route('member'));

        $member = $id === null
            ? null
            : $this->members($this->context($request)->team->id)->where('team_members.user_id', $id)->first();

        return $member ?? throw Problem::notFound('member', $request->route('member'));
    }
}
