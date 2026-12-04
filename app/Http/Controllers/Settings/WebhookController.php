<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Webhooks\CreateWebhookEndpoint;
use App\Actions\Webhooks\DeleteWebhookEndpoint;
use App\Actions\Webhooks\RedeliverWebhook;
use App\Actions\Webhooks\RotateWebhookSecret;
use App\Actions\Webhooks\SendTestWebhook;
use App\Actions\Webhooks\UpdateWebhookEndpoint;
use App\Billing\UpgradeUrl;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Enums\WebhookDeliveryStatus;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Team;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\DeliveryPolicy;
use App\Webhooks\WebhookEventType;
use App\Webhooks\WebhookPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Webhooks settings page of a workspace: endpoints, their events,
 * their recent deliveries, and the actions on them. Everything it does goes
 * through App\Actions\Webhooks, which the REST API will call too.
 */
class WebhookController extends Controller
{
    /** Session key of a secret that was just made or rotated: shown once, then gone. */
    public const SECRET = 'webhookSecret';

    /** Deliveries shown under each endpoint. */
    public const RECENT_DELIVERIES = 15;

    public function index(Request $request, Team $team, Entitlements $entitlements): Response
    {
        Gate::authorize('workspace', [TeamPermission::ViewDeveloper, $team]);

        $endpoints = WebhookEndpoint::query()
            ->where('team_id', $team->id)
            ->latest()
            ->latest('id')
            ->get();

        return Inertia::render('settings/webhooks', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'slug' => $team->slug],
            'endpoints' => $endpoints->map(fn (WebhookEndpoint $endpoint) => [
                ...WebhookPresenter::endpoint($endpoint),
                'deliveries' => $endpoint->deliveries()
                    ->latest()
                    ->latest('id')
                    ->limit(self::RECENT_DELIVERIES)
                    ->get()
                    ->map(fn (WebhookDelivery $delivery) => WebhookPresenter::delivery($delivery))
                    ->all(),
            ])->all(),
            'events' => WebhookEventType::catalog(),
            // The choices of the channel filter: an endpoint can be limited to events about some channels.
            'channels' => Channel::query()
                ->where('team_id', $team->id)
                ->connected()
                ->orderBy('position')
                ->orderBy('created_at')
                ->get()
                ->map(fn (Channel $channel) => ['id' => $channel->id, 'platform' => $channel->platform, 'name' => $channel->name, 'handle' => $channel->handle])
                ->values()
                ->all(),
            'limit' => ['used' => $endpoints->count(), 'allowed' => DeliveryPolicy::maxEndpoints()],
            // Webhooks come with API access; without it the page explains instead of offering the form.
            'available' => $entitlements->for($team)->allows(Feature::Api),
            // Where the plan is changed, for the "See plans" link next to that explanation.
            'upgradeUrl' => UpgradeUrl::for($team),
            'can' => ['manage' => $request->user()->hasTeamPermission($team, TeamPermission::ManageWebhooks)],
            // `{ endpointId, secret }` right after creating or rotating, never again.
            'secret' => $request->session()->get(self::SECRET),
        ]);
    }

    public function store(Request $request, Team $team, CreateWebhookEndpoint $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageWebhooks, $team]);

        $endpoint = $action->handle($request->user(), $team, $request->only(['url', 'events', 'description', 'channel_ids', 'livemode']));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Endpoint added. Copy its signing secret now.']);

        return $this->back($team)->with(self::SECRET, ['endpointId' => $endpoint->id, 'secret' => $endpoint->secret]);
    }

    /**
     * Change the address, events, description or channels, or pause and enable.
     */
    public function update(Request $request, Team $team, UpdateWebhookEndpoint $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageWebhooks, $team]);

        $endpoint = $this->endpoint($request, $team);
        $was = $endpoint->status;

        $endpoint = $action->handle($request->user(), $endpoint, $request->only(['url', 'events', 'description', 'channel_ids', 'status']));

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $was === $endpoint->status => 'Endpoint saved.',
            $endpoint->isEnabled() => 'Endpoint enabled. New events are sent to it again.',
            default => 'Endpoint paused. Events that happen now are not sent later.',
        }]);

        return $this->back($team);
    }

    public function destroy(Request $request, Team $team, DeleteWebhookEndpoint $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageWebhooks, $team]);

        $action->handle($request->user(), $this->endpoint($request, $team));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Endpoint deleted.']);

        return $this->back($team);
    }

    /**
     * A new signing secret. The old one keeps working for 24 hours.
     */
    public function rotate(Request $request, Team $team, RotateWebhookSecret $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageWebhooks, $team]);

        $endpoint = $action->handle($request->user(), $this->endpoint($request, $team));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'New signing secret made. The old one works for 24 more hours.']);

        return $this->back($team)->with(self::SECRET, ['endpointId' => $endpoint->id, 'secret' => $endpoint->secret]);
    }

    /**
     * "Send test event": sent in this request, so the answer is known when the page comes back.
     */
    public function test(Request $request, Team $team, SendTestWebhook $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageWebhooks, $team]);

        $delivery = $action->handle($request->user(), $this->endpoint($request, $team));

        Inertia::flash('toast', $delivery->status === WebhookDeliveryStatus::Succeeded
            ? ['type' => 'success', 'message' => "Test event delivered. The endpoint answered {$delivery->response_status}."]
            : ['type' => 'error', 'message' => 'The test event was not accepted: '.self::problem($delivery).'.']);

        return $this->back($team);
    }

    /**
     * "Resend" one delivery of the log.
     */
    public function resend(Request $request, Team $team, RedeliverWebhook $action): RedirectResponse
    {
        Gate::authorize('workspace', [TeamPermission::ManageWebhooks, $team]);

        $endpoint = $this->endpoint($request, $team);
        $id = $request->route('delivery');

        abort_unless(is_string($id) && Str::isUuid($id), 404);

        $delivery = WebhookDelivery::query()
            ->where('team_id', $team->id)
            ->where('webhook_endpoint_id', $endpoint->id)
            ->findOrFail($id);

        $action->handle($request->user(), $delivery->setRelation('endpoint', $endpoint));

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sending that event again.']);

        return $this->back($team);
    }

    /**
     * The endpoint in the URL, looked up inside the workspace in the URL.
     * Never by route model binding, so no lookup can skip the workspace.
     */
    private function endpoint(Request $request, Team $team): WebhookEndpoint
    {
        $id = $request->route('webhook');

        abort_unless(is_string($id) && Str::isUuid($id), 404);

        return WebhookEndpoint::query()->where('team_id', $team->id)->findOrFail($id)->setRelation('team', $team);
    }

    private function back(Team $team): RedirectResponse
    {
        return to_route('webhooks.index', ['team' => $team->slug]);
    }

    /**
     * Why a delivery failed, in a few words for a toast.
     */
    private static function problem(WebhookDelivery $delivery): string
    {
        return match ($delivery->error) {
            'timeout' => 'the endpoint took longer than 10 seconds',
            'dns_error' => 'the address could not be found',
            'tls_error' => 'the secure connection failed',
            'blocked_address' => 'the address points to a private network',
            'connection_failed' => 'the connection failed',
            default => $delivery->response_status === null ? 'no answer' : "the endpoint answered {$delivery->response_status}",
        };
    }
}
