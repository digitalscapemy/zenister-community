<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Members\MemberAdmin;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Enums\TeamRole;
use App\Models\TeamInvitation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * Invitations to the workspace (docs/API.md section 4.2): who was invited,
 * invite someone by email, take an invitation back. The rules are those of
 * the Workspaces screen (App\Api\Members\MemberAdmin): nobody is invited
 * as owner or above the inviter's own role, and an invitation that waits
 * for an answer holds a seat of the plan's members.
 *
 * An invitation sends an email to a real person: a test key reads
 * invitations and never sends or cancels one.
 */
class InviteController extends ApiController
{
    private const STATUSES = ['pending', 'accepted', 'expired'];

    /**
     * E04 · `GET /invites`. Sort: `-created_at` (fixed).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $statuses = Input::oneOf('status', $query['status'] ?? null, self::STATUSES);

        $invitations = TeamInvitation::query()
            ->where('team_id', $context->team->id)
            ->when($statuses !== [], fn ($invitations) => $invitations->where(function ($invitations) use ($statuses) {
                foreach ($statuses as $status) {
                    $invitations->orWhere(fn ($invitations) => match ($status) {
                        'accepted' => $invitations->whereNotNull('accepted_at'),
                        'expired' => $invitations->whereNull('accepted_at')->whereNotNull('expires_at')->where('expires_at', '<=', now()),
                        default => MemberAdmin::pending($invitations),
                    });
                }
            }));

        [$rows, $next] = CursorPaginator::paginate(
            $invitations,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "invites|{$context->team->id}|".implode(',', $statuses),
            fn (TeamInvitation $invitation) => $invitation->getRawOriginal('created_at'),
            fn (TeamInvitation $invitation) => $invitation->id,
        );

        return $this->page(array_values($rows->map(fn (TeamInvitation $invitation) => self::present($invitation))->all()), $next);
    }

    /**
     * E05 · `POST /invites`: send an invitation by email.
     */
    public function store(Request $request, MemberAdmin $admin): JsonResponse
    {
        $body = Input::body($request, ['email' => true, 'role' => true]);

        $input = Validator::make($body, [
            'email' => ['required', 'string', 'email', 'max:255'],
            'role' => ['required', 'string', 'in:'.implode(',', array_column(TeamRole::cases(), 'value'))],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('send an invitation: it would email a real person');

        $invitation = $admin->invite($context->team, $context->actor, $input['email'], TeamRole::from($input['role']));

        return response()->json(self::present($invitation), 201);
    }

    /**
     * `DELETE /invites/{invite_id}`: take an invitation back.
     */
    public function destroy(Request $request, MemberAdmin $admin): Response
    {
        Input::query($request, []);

        $context = $this->context($request);
        $context->requireLive('cancel an invitation: invitations are real');

        $id = PublicId::int(PublicId::INVITE, $request->route('invite'));

        $invitation = $id === null
            ? null
            : TeamInvitation::query()->where('team_id', $context->team->id)->find($id);

        $admin->cancel($context->team, $context->actor, $invitation ?? throw Problem::notFound('invite', $request->route('invite')));

        return response()->noContent();
    }

    /**
     * The Invite object.
     *
     * @return array<string, mixed>
     */
    public static function present(TeamInvitation $invitation): array
    {
        return [
            'id' => PublicId::encode(PublicId::INVITE, $invitation->id),
            'email' => $invitation->email,
            'role' => $invitation->role->value,
            // Null = every channel. Sets do not exist yet.
            'sets' => null,
            'status' => match (true) {
                $invitation->isAccepted() => 'accepted',
                $invitation->isExpired() => 'expired',
                default => 'pending',
            },
            'invited_by' => PublicId::encode(PublicId::MEMBER, $invitation->invited_by),
            'expires_at' => ApiTime::format($invitation->expires_at),
            'accepted_at' => ApiTime::format($invitation->accepted_at),
            'created_at' => ApiTime::format($invitation->created_at),
        ];
    }
}
