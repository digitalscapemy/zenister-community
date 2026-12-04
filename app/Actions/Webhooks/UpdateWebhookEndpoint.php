<?php

namespace App\Actions\Webhooks;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\WebhookEndpointStatus;
use App\Exceptions\FeatureNotInPlan;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookInput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Change an endpoint (docs/API.md E63): its address, events, description,
 * channel filter, and whether it is switched on. Only the keys that are
 * present in `$input` are changed.
 *
 * Webhooks come with API access. A workspace whose plan lost it keeps its
 * endpoints and may still pause one, but nothing else about them can be
 * changed until the plan allows webhooks again.
 *
 * `status: enabled` also brings back an endpoint Zenister switched off, and
 * starts its failure count from zero. Events that happened while it was off
 * are not sent.
 */
class UpdateWebhookEndpoint
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * @param  array{url?: mixed, events?: mixed, description?: mixed, channel_ids?: mixed, status?: mixed}  $input
     *
     * @throws AuthorizationException|ValidationException|FeatureNotInPlan
     */
    public function handle(User $actor, WebhookEndpoint $endpoint, array $input): WebhookEndpoint
    {
        $team = $endpoint->team;

        WebhookInput::authorize($actor, $team);

        // Pausing is the one change a plan without webhooks still allows.
        if (array_diff(array_keys($input), ['status']) !== [] || ($input['status'] ?? null) !== WebhookEndpointStatus::Paused->value) {
            $this->entitlements->for($team)->ensureFeature(Feature::Api);
        }

        return DB::transaction(function () use ($actor, $endpoint, $team, $input) {
            $endpoint = WebhookEndpoint::query()->where('team_id', $team->id)->lockForUpdate()->findOrFail($endpoint->id);

            $before = self::snapshot($endpoint);

            if (array_key_exists('url', $input)) {
                $endpoint->url = WebhookInput::url($input['url'], $team, $endpoint->id, $endpoint->livemode);
            }

            if (array_key_exists('events', $input)) {
                $endpoint->events = WebhookInput::events($input['events']);
            }

            if (array_key_exists('description', $input)) {
                $endpoint->description = WebhookInput::description($input['description']);
            }

            if (array_key_exists('channel_ids', $input)) {
                $endpoint->channel_ids = WebhookInput::channelIds($input['channel_ids'], $team);
            }

            if (array_key_exists('status', $input)) {
                $this->setStatus($endpoint, $input['status']);
            }

            if (! $endpoint->isDirty()) {
                return $endpoint;
            }

            $endpoint->save();

            $after = self::snapshot($endpoint);

            if ($before['status'] !== $after['status']) {
                Audit::record($endpoint->isEnabled() ? 'webhook.enabled' : 'webhook.paused', $endpoint, ['from' => $before['status'], 'to' => $after['status']], $team, $endpoint->displayUrl(), $actor);
            }

            unset($before['status'], $after['status']);

            if (($changes = Audit::diff($before, $after)) !== []) {
                Audit::record('webhook.updated', $endpoint, $changes, $team, $endpoint->displayUrl(), $actor);
            }

            return $endpoint;
        });
    }

    /**
     * @throws ValidationException|FeatureNotInPlan
     */
    private function setStatus(WebhookEndpoint $endpoint, mixed $status): void
    {
        $to = is_string($status) ? WebhookEndpointStatus::tryFrom($status) : null;

        // `disabled` is Zenister's to set, never a member's.
        if ($to === null || $to === WebhookEndpointStatus::Disabled) {
            throw ValidationException::withMessages(['status' => 'An endpoint can be enabled or paused.']);
        }

        if ($to === $endpoint->status) {
            return;
        }

        if ($to === WebhookEndpointStatus::Enabled) {
            $this->entitlements->for($endpoint->team)->ensureFeature(Feature::Api);

            // A fresh start: the run of failures that switched it off is over.
            $endpoint->forceFill([
                'disabled_reason' => null,
                'consecutive_failures' => 0,
                'failing_since' => null,
                'warned_at' => null,
            ]);
        }

        $endpoint->status = $to;
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(WebhookEndpoint $endpoint): array
    {
        return [
            // Without the query string, which may hold a token; the hash still shows that it changed.
            'url' => $endpoint->displayUrl(),
            'url_hash' => substr(hash('sha256', $endpoint->url), 0, 12),
            'events' => $endpoint->events,
            'description' => $endpoint->description,
            'channel_ids' => $endpoint->channel_ids,
            'status' => $endpoint->status->value,
        ];
    }
}
