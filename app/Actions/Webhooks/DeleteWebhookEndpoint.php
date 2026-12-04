<?php

namespace App\Actions\Webhooks;

use App\Audit\Audit;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Delete an endpoint (docs/API.md E64) with its secret and its delivery
 * log. Deliveries still waiting for a retry go with it; the audit log keeps
 * the fact that it existed.
 */
class DeleteWebhookEndpoint
{
    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, WebhookEndpoint $endpoint): void
    {
        $team = $endpoint->team;

        WebhookInput::authorize($actor, $team);

        DB::transaction(function () use ($actor, $endpoint, $team) {
            Audit::record('webhook.deleted', $endpoint, ['url' => $endpoint->displayUrl(), 'events' => $endpoint->events], $team, $endpoint->displayUrl(), $actor);

            $endpoint->delete();
        });
    }
}
