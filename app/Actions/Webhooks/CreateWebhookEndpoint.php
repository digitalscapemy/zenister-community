<?php

namespace App\Actions\Webhooks;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Exceptions\FeatureNotInPlan;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Webhooks\DeliveryPolicy;
use App\Webhooks\WebhookInput;
use App\Webhooks\WebhookSignature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Add an endpoint to a workspace (docs/API.md E62). Zenister makes the
 * secret; the caller shows `$endpoint->secret` once and never again.
 */
class CreateWebhookEndpoint
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  array{url?: mixed, events?: mixed, description?: mixed, channel_ids?: mixed, livemode?: mixed}  $input  `livemode` false makes a test endpoint (events of test API keys only); it cannot be changed later.
     *
     * @throws AuthorizationException|ValidationException|FeatureNotInPlan
     */
    public function handle(User $actor, Team $team, array $input): WebhookEndpoint
    {
        WebhookInput::authorize($actor, $team);

        $this->entitlements->for($team)->ensureFeature(Feature::Api);

        return DB::transaction(function () use ($actor, $team, $input) {
            // One at a time per workspace, so two cannot both take the last free place.
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            if (WebhookEndpoint::query()->where('team_id', $team->id)->count() >= DeliveryPolicy::maxEndpoints()) {
                throw ValidationException::withMessages(['url' => 'A workspace can have '.DeliveryPolicy::maxEndpoints().' webhook endpoints. Delete one first.']);
            }

            $endpoint = new WebhookEndpoint([
                'team_id' => $team->id,
                'url' => WebhookInput::url($input['url'] ?? null, $team, null, WebhookInput::livemode($input['livemode'] ?? null)),
                'events' => WebhookInput::events($input['events'] ?? null),
                'description' => WebhookInput::description($input['description'] ?? null),
                'channel_ids' => WebhookInput::channelIds($input['channel_ids'] ?? null, $team),
                'livemode' => WebhookInput::livemode($input['livemode'] ?? null),
                'created_by' => $actor->id,
            ]);

            $endpoint->secret = WebhookSignature::newSecret();
            $endpoint->save();

            Audit::record('webhook.created', $endpoint, ['url' => $endpoint->displayUrl(), 'events' => $endpoint->events, 'channel_ids' => $endpoint->channel_ids, 'livemode' => $endpoint->livemode], $team, $endpoint->displayUrl(), $actor);

            return $endpoint;
        });
    }
}
