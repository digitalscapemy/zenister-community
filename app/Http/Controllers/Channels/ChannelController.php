<?php

namespace App\Http\Controllers\Channels;

use App\Actions\Channels\CheckChannelHealth;
use App\Actions\Channels\DisconnectChannel;
use App\Actions\Channels\SetChannelPaused;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Manifest\OptionField;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\ErrorKind;
use App\Connectors\Runtime\PendingConnect;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Team;
use App\Posts\PostAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ChannelController extends Controller
{
    /** Session key of the one-line outcome shown after coming back from a platform. */
    public const NOTICE = 'channelNotice';

    /**
     * The Channels screen: what is connected, and what can be.
     */
    public function index(Request $request, ConnectorRegistry $registry, Entitlements $entitlements): Response
    {
        Gate::authorize('workspace', TeamPermission::ViewChannels);

        $team = $this->team($request);
        $plan = $entitlements->for($team);

        $channels = Channel::query()
            ->where('team_id', $team->id)
            ->connected()
            // Only what the list needs: the token columns stay in the database.
            ->with(['credential' => fn ($query) => $query->select(['channel_id', 'expires_at', 'refreshable'])])
            ->orderBy('position')
            ->orderBy('created_at')
            ->get()
            ->map(fn (Channel $channel) => [
                'id' => $channel->id,
                'platform' => $channel->platform,
                'kind' => $channel->kind,
                'name' => $channel->name,
                'handle' => $channel->handle,
                'avatarUrl' => $channel->avatar_url,
                'profileUrl' => $channel->profile_url,
                'status' => $channel->status->value,
                'statusReason' => $channel->status_reason,
                'lastHealthCheckAt' => $channel->last_health_check_at?->toIso8601String(),
                'lastHealthError' => $channel->last_health_error,
                'connectedAt' => $channel->created_at?->toIso8601String(),
                // Set only when the token will run out and cannot renew itself.
                'expiresAt' => $channel->credential?->refreshable === false
                    ? $channel->credential->expires_at?->toIso8601String()
                    : null,
            ]);

        $platforms = [];

        foreach ($registry->manifests() as $platform => $manifest) {
            $platforms[] = [
                ...$manifest->toArray(),
                'availability' => $registry->availability($team, $platform),
                'can_publish' => $registry->get($platform) instanceof Publisher,
            ];
        }

        return Inertia::render('channels', [
            'channels' => $channels,
            'platforms' => $platforms,
            'limit' => [
                'used' => $plan->used(Limit::Channels),
                'allowed' => $plan->limit(Limit::Channels),
            ],
            'pendingCode' => $this->pendingCode($request, $team),
            'notice' => $request->session()->get(self::NOTICE),
        ]);
    }

    public function pause(Request $request, SetChannelPaused $action): RedirectResponse
    {
        return $this->setPaused($request, $action, true);
    }

    public function resume(Request $request, SetChannelPaused $action): RedirectResponse
    {
        return $this->setPaused($request, $action, false);
    }

    /**
     * "Check now": ask the platform whether the connection still works.
     */
    public function check(Request $request, CheckChannelHealth $action): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ConnectChannels);

        $channel = $this->channel($request);
        $problem = $action->handle($channel);

        Inertia::flash('toast', $problem === null
            ? ['type' => 'success', 'message' => "{$channel->name} is connected and healthy."]
            : ['type' => 'error', 'message' => $problem->getMessage()]);

        return back();
    }

    /**
     * Disconnect, after the person typed the channel's name to confirm.
     */
    public function destroy(Request $request, DisconnectChannel $action): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ConnectChannels);

        $channel = $this->channel($request);

        if (trim((string) $request->input('name')) !== $channel->name) {
            return back()->withErrors(['name' => 'Type the channel name exactly as shown to confirm.']);
        }

        $action->handle($channel);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$channel->name} was disconnected."]);

        return back();
    }

    /**
     * The choices of one platform option for the composer (a Pinterest
     * board, who may see a TikTok), asked from the platform as JSON. Only
     * the kinds the connector's manifest lists as options can be asked for,
     * and only the option a kind depends on is passed along.
     */
    public function resources(Request $request, ConnectorRegistry $registry, ChannelContexts $contexts): JsonResponse
    {
        $team = $this->team($request);
        $access = PostAccess::for($request->user(), $team);
        $access->authorize($access->canDraft());

        $channel = $this->channel($request);
        $kind = (string) $request->route('kind');
        $publisher = $registry->has($channel->platform) ? $registry->publisher($channel->platform) : null;

        abort_if($publisher === null, 404);

        $field = collect($registry->get($channel->platform)->manifest()->options)
            ->first(fn (OptionField $option) => $option->type === OptionField::RESOURCE && $option->resource === $kind);

        abort_if($field === null, 404);

        $params = [];

        if ($field->dependsOn !== null) {
            $value = $request->query($field->dependsOn);

            if (! is_string($value) || $value === '' || strlen($value) > 200) {
                return response()->json(['data' => []]);
            }

            $params[$field->dependsOn] = $value;
        }

        try {
            $items = $publisher->resources($kind, $contexts->for($channel), $params);
        } catch (ConnectorException $problem) {
            // 424 when the platform refused: not a 5xx, so the composer shows the connector's own sentence.
            return response()->json([
                'message' => $problem->getMessage(),
                'code' => $problem->kind === ErrorKind::Auth ? 'channel_reconnect_required' : 'platform_error',
            ], $problem->kind === ErrorKind::InvalidInput ? 422 : 424);
        }

        $data = [];

        foreach ($items as $item) {
            if (($item['id'] ?? '') === '') {
                continue;
            }

            $data[] = ['id' => (string) $item['id'], 'name' => (string) ($item['name'] ?? $item['id'])];
        }

        return response()->json(['data' => $data]);
    }

    private function setPaused(Request $request, SetChannelPaused $action, bool $paused): RedirectResponse
    {
        Gate::authorize('workspace', TeamPermission::ConnectChannels);

        $channel = $this->channel($request);

        Inertia::flash('toast', $action->handle($channel, $paused)
            ? ['type' => 'success', 'message' => $paused ? "{$channel->name} is paused. Its posts will wait." : "{$channel->name} is active again."]
            : ['type' => 'error', 'message' => $paused ? 'Only a healthy channel can be paused.' : 'This channel is not paused.']);

        return back();
    }

    private function team(Request $request): Team
    {
        // EnsureTeamMembership has made the workspace in the URL the current one.
        return $request->user()->currentTeam ?? abort(403);
    }

    /**
     * The connected channel in the URL, looked up inside the current
     * workspace. Never by route model binding, so no lookup can skip the
     * workspace.
     */
    private function channel(Request $request): Channel
    {
        $id = $request->route('channel');

        abort_unless(is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);

        return Channel::query()
            ->where('team_id', $this->team($request)->id)
            ->connected()
            ->findOrFail($id);
    }

    /**
     * A one-time code the person still has to post (Telegram), so the
     * dialog can show it again after a reload.
     *
     * @return array<string, mixed>|null
     */
    private function pendingCode(Request $request, Team $team): ?array
    {
        foreach (array_keys((array) $request->session()->get('connect', [])) as $platform) {
            $pending = PendingConnect::fromArray($request->session()->get(PendingConnect::sessionKey((string) $platform)));

            if ($pending === null || $pending->code === null || $pending->isExpired()
                || $pending->teamId !== $team->id || $pending->userId !== $request->user()->id) {
                continue;
            }

            return [
                'platform' => $pending->platform,
                'code' => $pending->code,
                'expiresAt' => $pending->expiresAt->toIso8601String(),
                'details' => $pending->details,
                'channelId' => $pending->channelId,
            ];
        }

        return null;
    }
}
