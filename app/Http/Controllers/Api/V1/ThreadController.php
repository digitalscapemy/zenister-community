<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Inbox\AddThreadNote;
use App\Actions\Inbox\BulkUpdateThreads;
use App\Actions\Inbox\ListThreads;
use App\Actions\Inbox\MarkThreadsRead;
use App\Actions\Inbox\RefreshInbox;
use App\Actions\Inbox\ReplyToThread;
use App\Actions\Inbox\UpdateThread;
use App\Api\ApiContext;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\InboxResource;
use App\Connectors\Inbox\InboxKind;
use App\Enums\TeamPermission;
use App\Inbox\InboxRefreshTooSoon;
use App\Inbox\ThreadQueries;
use App\Inbox\ThreadStatus;
use App\Models\Channel;
use App\Models\InboxMessage;
use App\Models\InboxNote;
use App\Models\InboxThread;
use App\Models\SavedReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * The inbox (docs/API.md section 4.10): comments, direct messages, reviews
 * and mentions as threads, their messages and the team's notes. Everything
 * goes through App\Actions\Inbox, as on the Inbox screen. The plan gate
 * (`402 feature_not_in_plan`) is on the routes.
 *
 * A conversation is `open` or `done`. Snoozing puts an open conversation
 * away until a time (`snoozed_until`): it stays `open`, leaves the open
 * list and is found with `status=snoozed` until then.
 *
 * Conversations are with real people: a test key reads them and never
 * replies, notes, assigns, snoozes or changes them.
 */
class ThreadController extends ApiController
{
    /** Messages and notes of one conversation that can be paged through: the newest of each. */
    private const STREAM = 200;

    public function __construct(private InboxResource $resource) {}

    /**
     * E36 · `GET /threads`. One list at a time: `open` (the default,
     * without what is snoozed), `snoozed` or `done`. Sort:
     * `-last_message_at` (fixed).
     */
    public function index(Request $request, ListThreads $list): JsonResponse
    {
        $query = Input::query($request, [
            'kind' => ['sometimes', 'string', 'in:'.implode(',', array_column(InboxKind::cases(), 'value'))],
            'status' => ['sometimes', 'string', 'in:'.implode(',', [...array_column(ThreadStatus::cases(), 'value'), ThreadQueries::SNOOZED])],
            'channel_id' => ['sometimes', 'string'],
            'assignee_member_id' => ['sometimes', 'string'],
            'unread' => ['sometimes', 'in:true,false,1,0'],
            'q' => ['sometimes', 'string', 'max:100'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);

        $filters = [
            'kind' => $query['kind'] ?? null,
            'status' => $query['status'] ?? ThreadStatus::Open->value,
            // An ID that is not a channel's, or not a member's, matches nothing.
            'channel' => isset($query['channel_id']) ? (PublicId::uuid(PublicId::CHANNEL, $query['channel_id']) ?? '00000000-0000-0000-0000-000000000000') : null,
            'assignee' => match (true) {
                ! isset($query['assignee_member_id']) => null,
                $query['assignee_member_id'] === 'none' => 'none',
                default => (string) (PublicId::int(PublicId::MEMBER, $query['assignee_member_id']) ?? 0),
            },
            'unread' => in_array($query['unread'] ?? null, ['true', '1'], true),
            'q' => $query['q'] ?? null,
            'limit' => (int) ($query['limit'] ?? 25),
        ];

        $fingerprint = "threads|{$context->team->id}|".json_encode($filters);

        if (isset($query['cursor'])) {
            $filters['before'] = (string) CursorPaginator::open($query['cursor'], $fingerprint);
        }

        $page = $list->handle($context->team, $context->actor, $filters);
        $page['threads']->load('postTarget');

        return $this->page(
            array_values($page['threads']->map(fn (InboxThread $thread) => $this->resource->thread($thread))->all()),
            $page['next'] === null ? null : CursorPaginator::seal($page['next'], $fingerprint),
        );
    }

    /**
     * E37 · `GET /threads/{thread_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        return response()->json($this->resource->thread($this->find($request, $this->context($request))));
    }

    /**
     * E38 · `PATCH /threads/{thread_id}`: status, assignee and snooze in
     * one request, and `unread: false` to mark the conversation read.
     * `snoozed_until` is a time (with a zone, at most a year ahead) or
     * null to end a snooze now.
     */
    public function update(Request $request, UpdateThread $action, MarkThreadsRead $read): JsonResponse
    {
        $body = Input::body($request, ['status' => true, 'assignee_member_id' => true, 'unread' => true, 'snoozed_until' => true]);

        $input = Validator::make($body, [
            'status' => ['sometimes', 'string', 'in:'.implode(',', array_column(ThreadStatus::cases(), 'value'))],
            'assignee_member_id' => ['sometimes', 'nullable', 'string'],
            'unread' => ['sometimes', 'boolean'],
            'snoozed_until' => ['sometimes', 'nullable', 'string'],
        ])->validate();

        $snooze = UpdateThread::KEEP;

        if (array_key_exists('snoozed_until', $input)) {
            $snooze = $input['snoozed_until'] === null ? null : Input::timestamp('snoozed_until', $input['snoozed_until']);
        }

        if (($input['unread'] ?? false) === true) {
            throw Problem::invalid('unread', 'invalid_value', 'A conversation can be marked as read (`unread: false`), not as unread.');
        }

        $context = $this->context($request);
        $context->requireLive('change a conversation: the inbox is real');

        // Reading clears the conversation for the whole team: only for who works in the inbox,
        // the rule of the Inbox screen (App\Actions\Inbox\MarkThreadsRead). Asked before anything changes.
        $marksRead = array_key_exists('unread', $input);

        if ($marksRead && ! $context->allows(TeamPermission::AssignInboxToSelf)) {
            throw Problem::roleForbidden(TeamPermission::AssignInboxToSelf, 'The member who created this key can look at the inbox, but not mark conversations as read.');
        }

        $thread = $this->find($request, $context);

        $assignee = UpdateThread::KEEP;

        if (array_key_exists('assignee_member_id', $input)) {
            $assignee = $input['assignee_member_id'] === null
                ? null
                : (PublicId::int(PublicId::MEMBER, $input['assignee_member_id'])
                    ?? throw Problem::invalid('assignee_member_id', 'unknown_reference', 'That person is not a member of this workspace.'));
        }

        $thread = $action->handle($thread, $context->actor, isset($input['status']) ? ThreadStatus::from($input['status']) : null, $assignee, $snooze);

        if ($marksRead) {
            $read->handle($context->team, $context->actor, [$thread->id]);
            $thread = $this->find($request, $context);
        }

        return response()->json($this->resource->thread($thread->load(['assignee', 'postTarget'])));
    }

    /**
     * `POST /threads/bulk`: one change to many conversations (at most 100):
     * `done`, `open`, `assign`, `read` or `snooze`. Each conversation goes
     * through the same rules as a single change; one that cannot be
     * changed does not stop the rest and is listed under `failed`.
     */
    public function bulk(Request $request, BulkUpdateThreads $action): JsonResponse
    {
        $body = Input::body($request, ['thread_ids' => true, 'action' => true, 'assignee_member_id' => true, 'snoozed_until' => true]);

        $input = Validator::make($body, [
            'thread_ids' => ['required', 'array', 'list', 'min:1', 'max:'.BulkUpdateThreads::MAX],
            'thread_ids.*' => ['string', 'distinct'],
            'action' => ['required', 'string', 'in:'.implode(',', BulkUpdateThreads::ACTIONS)],
            'assignee_member_id' => ['present_if:action,'.BulkUpdateThreads::ASSIGN, 'prohibited_unless:action,'.BulkUpdateThreads::ASSIGN, 'nullable', 'string'],
            'snoozed_until' => ['present_if:action,'.BulkUpdateThreads::SNOOZE, 'prohibited_unless:action,'.BulkUpdateThreads::SNOOZE, 'nullable', 'string'],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('change conversations: the inbox is real');

        $assignee = null;

        if (isset($input['assignee_member_id'])) {
            $assignee = PublicId::int(PublicId::MEMBER, $input['assignee_member_id'])
                ?? throw Problem::invalid('assignee_member_id', 'unknown_reference', 'That person is not a member of this workspace.');
        }

        $until = isset($input['snoozed_until']) ? Input::timestamp('snoozed_until', $input['snoozed_until']) : null;

        // Public IDs to record IDs; what is not a thread ID at all can only fail.
        $ids = [];
        $failed = [];

        foreach ($input['thread_ids'] as $publicId) {
            $uuid = PublicId::uuid(PublicId::THREAD, $publicId);

            if ($uuid === null) {
                $failed[] = ['id' => $publicId, 'detail' => 'No thread with this ID exists in this workspace.'];

                continue;
            }

            $ids[$uuid] = $publicId;
        }

        $result = $action->handle($context->team, $context->actor, array_keys($ids), $input['action'], $assignee, $until);

        foreach ($result['failed'] as $uuid => $detail) {
            $failed[] = ['id' => $ids[$uuid], 'detail' => $detail];
        }

        // Named, but not in this workspace.
        foreach (array_diff(array_keys($ids), $result['updated'], array_keys($result['failed'])) as $uuid) {
            $failed[] = ['id' => $ids[$uuid], 'detail' => 'No thread with this ID exists in this workspace.'];
        }

        return response()->json([
            'updated' => array_map(fn (string $uuid) => $ids[$uuid], $result['updated']),
            'failed' => $failed,
        ]);
    }

    /**
     * `POST /threads/sync`: ask the platforms for what is new now, for
     * every channel or one (`channel_id`), instead of at the next
     * automatic pull. The pulls run in the background. Once per workspace
     * every 30 seconds (`429 rate_limited`). It only reads the platforms,
     * so a test key may ask too.
     */
    public function sync(Request $request, RefreshInbox $action): JsonResponse
    {
        $body = Input::body($request, ['channel_id' => true]);

        $input = Validator::make($body, [
            'channel_id' => ['sometimes', 'nullable', 'string'],
        ])->validate();

        $context = $this->context($request);
        $channel = null;

        if (isset($input['channel_id'])) {
            $uuid = PublicId::uuid(PublicId::CHANNEL, $input['channel_id']);
            $channel = ($uuid === null ? null : Channel::query()->where('team_id', $context->team->id)->find($uuid))
                ?? throw Problem::notFound('channel', $input['channel_id']);
        }

        try {
            $queued = $action->handle($context->team, $channel);
        } catch (InboxRefreshTooSoon $e) {
            throw new Problem('rate_limited', Response::HTTP_TOO_MANY_REQUESTS, $e->getMessage(), ['retry_after' => $e->retryAfter], ['Retry-After' => (string) $e->retryAfter]);
        }

        return response()->json([
            'queued' => $queued,
            'channel_id' => $channel === null ? null : PublicId::encode(PublicId::CHANNEL, $channel->id),
        ]);
    }

    /**
     * E39 · `GET /threads/{thread_id}/messages`: messages and internal
     * notes in one stream. Sort: `-sent_at` (default), `sent_at`. Covers
     * the newest 200 messages and 200 notes of the conversation.
     */
    public function messages(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'kind' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string', 'in:-sent_at,sent_at'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $thread = $this->find($request, $context);
        $kinds = Input::oneOf('kind', $query['kind'] ?? null, ['inbound', 'outbound', 'note']);
        $sort = $query['sort'] ?? '-sent_at';

        $stream = [];

        if ($kinds === [] || array_intersect($kinds, ['inbound', 'outbound']) !== []) {
            $messages = InboxMessage::query()
                ->where('thread_id', $thread->id)
                ->with('sender')
                ->latest('sent_at')
                ->latest('id')
                ->limit(self::STREAM)
                ->get();

            foreach ($messages as $message) {
                $stream[] = $this->resource->message($thread, $message);
            }
        }

        if ($kinds === [] || in_array('note', $kinds, true)) {
            $notes = InboxNote::query()->where('thread_id', $thread->id)->with('author')->latest()->latest('id')->limit(self::STREAM)->get();

            foreach ($notes as $note) {
                $stream[] = $this->resource->note($thread, $note);
            }
        }

        if ($kinds !== []) {
            $stream = array_values(array_filter($stream, fn (array $item) => in_array($item['kind'], $kinds, true)));
        }

        usort($stream, fn (array $a, array $b) => $sort === 'sent_at'
            ? [$a['sent_at'], $a['id']] <=> [$b['sent_at'], $b['id']]
            : [$b['sent_at'], $b['id']] <=> [$a['sent_at'], $a['id']]);

        [$page, $next] = CursorPaginator::slice($stream, (int) ($query['limit'] ?? 25), $query['cursor'] ?? null, "messages|{$thread->id}|{$sort}|".implode(',', $kinds));

        return $this->page($page, $next);
    }

    /**
     * E40 · `POST /threads/{thread_id}/messages`: reply on the platform.
     * Answers at once with the reply as `sending`; a job sends it.
     */
    public function reply(Request $request, ReplyToThread $action): JsonResponse
    {
        $body = Input::body($request, ['text' => true, 'saved_reply_id' => true, 'reply_to_message_id' => true, 'set_status' => true]);

        $input = Validator::make($body, [
            'text' => ['required_without:saved_reply_id', 'nullable', 'string', 'max:10000'],
            'saved_reply_id' => ['sometimes', 'nullable', 'string'],
            'reply_to_message_id' => ['sometimes', 'nullable', 'string'],
            'set_status' => ['sometimes', 'string', 'in:open,done'],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('reply in the inbox: the reply would reach a real person');

        $thread = $this->find($request, $context);
        $saved = null;

        if (isset($input['saved_reply_id'])) {
            $saved = SavedReply::query()
                ->where('team_id', $context->team->id)
                ->find(PublicId::uuid(PublicId::SAVED_REPLY, $input['saved_reply_id']) ?? '')
                ?? throw Problem::invalid('saved_reply_id', 'unknown_reference', 'No saved reply with this ID exists in this workspace.');
        }

        // The message answered: on a comment conversation the reply goes under it. The newest inbound one when not named.
        $answering = isset($input['reply_to_message_id'])
            ? $action->answerable($thread, PublicId::uuid(PublicId::MESSAGE, $input['reply_to_message_id']) ?? '')
            : null;

        $message = $action->handle(
            $thread,
            (string) ($input['text'] ?? $saved?->body),
            $context->actor,
            ($input['set_status'] ?? null) === 'done',
            $saved,
            'api',
            $answering,
        );

        // The job may have run already (sync queue): answer with what is true now.
        return response()->json($this->resource->message($thread, $message->refresh()->setRelation('sender', $context->actor)), Response::HTTP_CREATED);
    }

    /**
     * E41 · `POST /threads/{thread_id}/notes`: an internal note. Never
     * sent to a platform.
     */
    public function note(Request $request, AddThreadNote $action): JsonResponse
    {
        $body = Input::body($request, ['text' => true]);

        $input = Validator::make($body, ['text' => ['required', 'string', 'max:'.AddThreadNote::MAX_LENGTH]])->validate();

        $context = $this->context($request);
        $context->requireLive('write a note: the inbox is real');

        $thread = $this->find($request, $context);

        return response()->json($this->resource->note($thread, $action->handle($thread, $context->actor, $input['text'])), Response::HTTP_CREATED);
    }

    /**
     * The conversation in the path, looked up inside the key's workspace.
     */
    private function find(Request $request, ApiContext $context): InboxThread
    {
        $id = $this->id($request, 'thread', PublicId::THREAD, 'thread');

        $thread = InboxThread::query()
            ->where('team_id', $context->team->id)
            ->with(['channel', 'assignee', 'postTarget'])
            ->find($id) ?? throw Problem::notFound('thread', $request->route('thread'));

        return $thread->setRelation('team', $context->team);
    }
}
