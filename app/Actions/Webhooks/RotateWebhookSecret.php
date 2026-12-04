<?php

namespace App\Actions\Webhooks;

use App\Audit\Audit;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookInput;
use App\Webhooks\WebhookSignature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Give an endpoint a new secret (docs/API.md E63, `rotate_secret`). The
 * old one keeps working for 24 hours: in that time every delivery carries
 * two signatures, so the receiver can switch over without losing events.
 *
 * The caller shows `$endpoint->secret` once and never again.
 */
class RotateWebhookSecret
{
    public const OVERLAP_HOURS = 24;

    /**
     * @throws AuthorizationException
     */
    public function handle(User $actor, WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $team = $endpoint->team;

        WebhookInput::authorize($actor, $team);

        return DB::transaction(function () use ($actor, $endpoint, $team) {
            $endpoint = WebhookEndpoint::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($endpoint->id);

            $endpoint->forceFill([
                'previous_secret' => $endpoint->secret,
                'previous_secret_expires_at' => now()->addHours(self::OVERLAP_HOURS),
                'secret' => WebhookSignature::newSecret(),
            ])->save();

            // The values never reach the log: Audit replaces anything under a key that looks like a secret.
            Audit::record('webhook.secret_rotated', $endpoint, ['previous_valid_until' => $endpoint->previous_secret_expires_at?->toIso8601String()], $team, $endpoint->displayUrl(), $actor);

            return $endpoint;
        });
    }
}
