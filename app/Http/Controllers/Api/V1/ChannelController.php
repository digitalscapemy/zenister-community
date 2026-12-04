<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Channels\DisconnectChannel;
use App\Actions\Channels\SetChannelPaused;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Api\Resources\ChannelResource;
use App\Connectors\ConnectorCatalog;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The workspace's channels (docs/API.md section 4.3): read them, look at
 * their health and limits, pause and resume them, ask the platform
 * whether a connection still works, and disconnect them.
 *
 * Connecting and reconnecting need a person in a browser: the API hands
 * out a link for that (ConnectLinkController). A channel that was
 * disconnected does not exist for the API.
 */
class ChannelController extends ApiController
{
    public function __construct(private ChannelResource $resource) {}

    /**
     * E06 · `GET /channels`. Sort: `name` (default), `-connected_at`.
     */
    public function index(Request $request, ConnectorCatalog $catalog): JsonResponse
    {
        $query = Input::query($request, [
            'platform' => ['sometimes', 'string'],
            'status' => ['sometimes', 'string'],
            'q' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', 'string', 'in:name,-connected_at'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $platforms = Input::oneOf('platform', $query['platform'] ?? null, $catalog->platforms());
        $statuses = Input::oneOf('status', $query['status'] ?? null, [ChannelStatus::Active->value, ChannelStatus::ReconnectRequired->value, ChannelStatus::Paused->value]);
        $search = trim((string) ($query['q'] ?? ''));
        $sort = $query['sort'] ?? 'name';

        $channels = Channel::query()
            ->where('team_id', $context->team->id)
            ->connected()
            ->with('credential:channel_id,expires_at')
            ->when($platforms !== [], fn ($channels) => $channels->whereIn('platform', $platforms))
            ->when($statuses !== [], fn ($channels) => $channels->whereIn('status', $statuses))
            ->when($search !== '', function ($channels) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';

                $channels->where(fn ($channels) => $channels
                    ->whereRaw("lower(name) like ? escape '\\'", [$like])
                    ->orWhereRaw("lower(coalesce(handle, '')) like ? escape '\\'", [$like]));
            });

        [$rows, $next] = CursorPaginator::paginate(
            $channels,
            $sort === 'name' ? 'name' : 'created_at',
            'id',
            $sort !== 'name',
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "channels|{$context->team->id}|{$sort}|".implode(',', $platforms).'|'.implode(',', $statuses)."|{$search}",
            fn (Channel $channel) => $sort === 'name' ? $channel->name : $channel->getRawOriginal('created_at'),
            fn (Channel $channel) => $channel->id,
        );

        return $this->page(array_values($rows->map(fn (Channel $channel) => $this->resource->present($channel))->all()), $next);
    }

    /**
     * E07 · `GET /channels/{channel_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->resource->present($this->channel($request)));
    }

    /**
     * E09 · `GET /channels/{channel_id}/health`. What is known, without
     * asking the platform.
     */
    public function health(Request $request): JsonResponse
    {
        return response()->json($this->resource->health($this->channel($request)));
    }

    /**
     * E10 · `GET /channels/{channel_id}/options`. The one place a
     * platform's limits are read from.
     */
    public function options(Request $request): JsonResponse
    {
        return response()->json($this->resource->options($this->channel($request)));
    }

    /**
     * `POST /channels/{channel_id}/pause`. Posts due for a paused channel wait.
     */
    public function pause(Request $request, SetChannelPaused $action): JsonResponse
    {
        return $this->setPaused($request, $action, true);
    }

    /**
     * `POST /channels/{channel_id}/resume`.
     */
    public function resume(Request $request, SetChannelPaused $action): JsonResponse
    {
        return $this->setPaused($request, $action, false);
    }

    /**
     * `POST /channels/{channel_id}/check`: ask the platform whether the
     * connection still works, then answer with the channel's health.
     */
    public function check(Request $request, CheckChannelHealth $action): JsonResponse
    {
        Input::body($request, []);

        // A check calls the platform and can mark the real channel as needing a reconnect.
        if (! $this->context($request)->livemode()) {
            throw new Problem('live_key_required', Response::HTTP_FORBIDDEN, 'A test key cannot run a health check: it would change a real channel. Use a live key, or read its health.');
        }

        $channel = $this->channel($request);

        $action->handle($channel);

        return response()->json($this->resource->health($channel->refresh()));
    }

    /**
     * E08 · `DELETE /channels/{channel_id}`: disconnect. The platform is
     * asked to forget the tokens, they are deleted here, and the channel's
     * posts and insights stay. Posts still waiting for it are held, as
     * when a channel is disconnected on the Channels screen.
     */
    public function destroy(Request $request, DisconnectChannel $action): HttpResponse
    {
        Input::query($request, []);

        // A test key reads real channels but never changes them.
        $this->context($request)->requireLive('disconnect a channel: channels are real');

        // The action reads the whole credential to revoke it: not the two columns the answers need.
        $action->handle($this->channel($request)->unsetRelation('credential'));

        return response()->noContent();
    }

    private function setPaused(Request $request, SetChannelPaused $action, bool $paused): JsonResponse
    {
        Input::body($request, []);

        // A test key reads real channels but never changes them.
        if (! $this->context($request)->livemode()) {
            throw new Problem('live_key_required', Response::HTTP_FORBIDDEN, 'A test key cannot pause or resume a channel: channels are real. Use a live key.');
        }

        $channel = $this->channel($request);

        if (! $action->handle($channel, $paused)) {
            throw Problem::invalidState(
                $paused ? 'Only a healthy channel can be paused.' : 'Only a paused channel can be resumed.',
                $channel->status->value,
                [$paused ? ChannelStatus::Active->value : ChannelStatus::Paused->value],
            );
        }

        return response()->json($this->resource->present($channel->refresh()));
    }

    /**
     * The channel in the path, looked up inside the key's workspace.
     */
    private function channel(Request $request): Channel
    {
        if ($request->isMethod('GET')) {
            Input::query($request, []);
        }

        $id = $this->id($request, 'channel', PublicId::CHANNEL, 'channel');

        return Channel::query()
            ->where('team_id', $this->context($request)->team->id)
            ->connected()
            ->with('credential:channel_id,expires_at')
            ->find($id) ?? throw Problem::notFound('channel', $request->route('channel'));
    }
}
