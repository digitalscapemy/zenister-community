<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Inbox\SaveSavedReply;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\InboxResource;
use App\Models\SavedReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * The workspace's saved replies (docs/API.md E42 to E44): texts the team
 * answers with again and again. Use one in a reply with `saved_reply_id`.
 */
class SavedReplyController extends ApiController
{
    /**
     * E42 · `GET /saved_replies`. Sort: `title` (fixed).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'q' => ['sometimes', 'string', 'max:100'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $search = trim((string) ($query['q'] ?? ''));

        $replies = SavedReply::query()
            ->where('team_id', $context->team->id)
            ->when($search !== '', function ($replies) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';

                $replies->where(fn ($replies) => $replies
                    ->whereRaw("lower(title) like ? escape '\\'", [$like])
                    ->orWhereRaw("lower(body) like ? escape '\\'", [$like]));
            });

        [$rows, $next] = CursorPaginator::paginate(
            $replies,
            'title',
            'id',
            false,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "saved_replies|{$context->team->id}|{$search}",
            fn (SavedReply $reply) => $reply->title,
            fn (SavedReply $reply) => $reply->id,
        );

        return $this->page(array_values($rows->map(fn (SavedReply $reply) => InboxResource::savedReply($reply))->all()), $next);
    }

    /**
     * E43 · `POST /saved_replies`. A title is unique in the workspace.
     */
    public function store(Request $request, SaveSavedReply $action): JsonResponse
    {
        $body = Input::body($request, ['title' => true, 'text' => true]);

        $input = Validator::make($body, [
            'title' => ['required', 'string', 'max:'.SaveSavedReply::MAX_TITLE],
            'text' => ['required', 'string', 'max:'.SaveSavedReply::MAX_BODY],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('add a saved reply: the inbox is real');

        $reply = $action->handle($context->team, $context->actor, $input['title'], $input['text']);

        return response()->json(InboxResource::savedReply($reply->refresh()), Response::HTTP_CREATED);
    }

    /**
     * E44 · `DELETE /saved_replies/{saved_reply_id}`.
     */
    public function destroy(Request $request, SaveSavedReply $action): Response
    {
        $context = $this->context($request);
        $context->requireLive('delete a saved reply');

        $id = $this->id($request, 'reply', PublicId::SAVED_REPLY, 'saved_reply');

        $reply = SavedReply::query()->where('team_id', $context->team->id)->find($id)
            ?? throw Problem::notFound('saved_reply', $request->route('reply'));

        $action->delete($reply->setRelation('team', $context->team), $context->actor);

        return response()->noContent();
    }
}
