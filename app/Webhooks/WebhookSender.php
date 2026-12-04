<?php

namespace App\Webhooks;

use App\Audit\Audit;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\TeamRole;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\Webhooks\WebhookEndpointFailingNotification;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Makes ONE attempt at one delivery and writes down how it went. See
 * docs/API.md sections 5.4 and 5.5.
 *
 * - The attempt is claimed with a lease first, so a job that arrives twice
 *   (or a sweep that finds the same row) sends once.
 * - The request goes through SafeHttp: https only, the host is resolved and
 *   refused when any address is private, the connection is pinned to the
 *   addresses that were checked, and redirects are not followed.
 * - Success is any 2xx within 10 seconds. Anything else is a failure and
 *   the next attempt is put on the row (`next_attempt_at`); the queue only
 *   carries a hint. After the 8th failure the delivery is `exhausted`.
 * - Nothing is sent for a workspace whose plan has no API access: the
 *   delivery ends as failed with `not_in_plan` and is not tried again.
 * - `410 Gone` switches the endpoint off at once. So does a long run of
 *   failures (`reviewHealth()`).
 */
class WebhookSender
{
    public const USER_AGENT = 'Zenister-Webhooks/1';

    public const ERROR_PAUSED = 'endpoint_paused';

    public const ERROR_DISABLED = 'endpoint_disabled';

    /** The workspace's plan has no API access (any more): nothing is sent, and nothing is tried again. */
    public const ERROR_NOT_IN_PLAN = 'not_in_plan';

    public function __construct(private Entitlements $entitlements) {}

    /**
     * @return WebhookDelivery|null The delivery after the attempt, or null when there was nothing to do (not due, taken by another worker, gone).
     */
    public function attempt(string $deliveryId): ?WebhookDelivery
    {
        if (! $this->claim($deliveryId)) {
            return null;
        }

        $delivery = WebhookDelivery::query()->with('endpoint')->find($deliveryId);

        if ($delivery === null) {
            return null;
        }

        $endpoint = $delivery->endpoint;

        // A test goes out whatever the endpoint's status: it is how a member checks before switching it back on.
        if (! $delivery->isTest() && ! $endpoint->isEnabled()) {
            return $this->finish($delivery, WebhookDeliveryStatus::Failed, [
                'error' => $endpoint->status === WebhookEndpointStatus::Paused ? self::ERROR_PAUSED : self::ERROR_DISABLED,
            ]);
        }

        // Webhooks come with API access. After a downgrade the endpoints stay, and what was waiting
        // (a retry, a resend) ends here without a request: not the endpoint's failure, so its health is untouched.
        if (! $this->entitlements->for($endpoint->team)->allows(Feature::Api)) {
            return $this->finish($delivery, WebhookDeliveryStatus::Failed, ['error' => self::ERROR_NOT_IN_PLAN]);
        }

        $started = microtime(true);
        $response = null;
        $error = null;

        try {
            $response = $this->send($endpoint, $delivery);
        } catch (UnsafeUrlException $e) {
            $error = str_contains($e->getMessage(), 'could not find') ? 'dns_error' : 'blocked_address';
        } catch (ConnectionException $e) {
            $error = self::connectionError($e);
        } catch (Throwable $e) {
            report($e);
            $error = 'connection_failed';
        }

        $result = [
            'attempts' => $delivery->attempts + 1,
            'last_attempt_at' => now(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'response_status' => $response?->status(),
            'response_excerpt' => $response === null ? null : self::excerpt($response->body()),
            'error' => $error,
        ];

        if ($response !== null && $response->successful()) {
            $this->recordSuccess($endpoint, $delivery);

            return $this->finish($delivery, WebhookDeliveryStatus::Succeeded, $result);
        }

        // A test is one attempt and says nothing about the endpoint's health.
        if ($delivery->isTest()) {
            return $this->finish($delivery, WebhookDeliveryStatus::Failed, $result);
        }

        $this->recordFailure($endpoint);

        // "This address is gone for good": stop sending, now.
        if ($response?->status() === 410) {
            $delivery = $this->finish($delivery, WebhookDeliveryStatus::Failed, $result);
            $this->disable($endpoint, WebhookEndpoint::DISABLED_GONE);

            return $delivery;
        }

        $next = DeliveryPolicy::nextAttemptAt($result['attempts'], self::retryAfter($response));

        if ($next === null) {
            $delivery = $this->finish($delivery, WebhookDeliveryStatus::Exhausted, $result);
            $this->reviewHealth($endpoint->refresh());

            return $delivery;
        }

        $delivery->forceFill([...$result, 'next_attempt_at' => $next, 'lease_expires_at' => null])->save();

        DeliverWebhookJob::dispatch($delivery->id)->delay($next);

        return $delivery;
    }

    /**
     * Switch an endpoint off when it has been failing for too long: nothing
     * delivered for 5 days AND at least 10 events out of attempts in that
     * time. Before that, after 2 days, its owners are warned once.
     *
     * @return bool Whether the endpoint was disabled.
     */
    public function reviewHealth(WebhookEndpoint $endpoint): bool
    {
        if (! $endpoint->isEnabled() || $endpoint->failing_since === null) {
            return false;
        }

        $since = $endpoint->failing_since;

        if ($since->lte(now()->subDays(DeliveryPolicy::disableAfterDays()))) {
            $exhausted = WebhookDelivery::query()
                ->where('webhook_endpoint_id', $endpoint->id)
                ->where('status', WebhookDeliveryStatus::Exhausted->value)
                ->where('completed_at', '>=', $since)
                ->count();

            if ($exhausted >= DeliveryPolicy::disableAfterExhausted()) {
                $this->disable($endpoint, WebhookEndpoint::DISABLED_CONSECUTIVE_FAILURES);

                return true;
            }
        }

        if ($endpoint->warned_at === null && $since->lte(now()->subDays(DeliveryPolicy::warnAfterDays()))) {
            $endpoint->forceFill(['warned_at' => now()])->save();
            $this->notify($endpoint, disabled: false);
        }

        return false;
    }

    /**
     * Switch an endpoint off on Zenister's side, say so in the audit log
     * and tell the workspace's owners and admins.
     */
    public function disable(WebhookEndpoint $endpoint, string $reason): void
    {
        $changed = WebhookEndpoint::query()
            ->whereKey($endpoint->id)
            ->where('status', WebhookEndpointStatus::Enabled->value)
            ->update(['status' => WebhookEndpointStatus::Disabled->value, 'disabled_reason' => $reason, 'updated_at' => now()]);

        if ($changed !== 1) {
            return;
        }

        $endpoint->refresh();

        Audit::system('webhook.disabled', $endpoint, ['reason' => $reason, 'consecutive_failures' => $endpoint->consecutive_failures], $endpoint->team, $endpoint->displayUrl());

        $this->notify($endpoint, disabled: true);
    }

    /**
     * Take the delivery for this attempt. Only one caller gets it, and
     * only when it is due.
     */
    private function claim(string $deliveryId): bool
    {
        return WebhookDelivery::query()
            ->whereKey($deliveryId)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now()))
            ->update(['lease_expires_at' => now()->addSeconds(DeliveryPolicy::leaseSeconds())]) === 1;
    }

    /**
     * @throws UnsafeUrlException|ConnectionException
     */
    private function send(WebhookEndpoint $endpoint, WebhookDelivery $delivery): Response
    {
        $body = $delivery->payload;

        // The time of THIS attempt: receivers refuse anything older than five minutes.
        $headers = WebhookSignature::headers($endpoint->signingSecrets(), $delivery->event_id, CarbonImmutable::now()->getTimestamp(), $body);

        return SafeHttp::pending($endpoint->url)
            ->timeout(DeliveryPolicy::timeout())
            ->connectTimeout(DeliveryPolicy::connectTimeout())
            ->withUserAgent(self::USER_AGENT)
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($endpoint->url);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function finish(WebhookDelivery $delivery, WebhookDeliveryStatus $status, array $attributes): WebhookDelivery
    {
        $delivery->forceFill([
            ...$attributes,
            'status' => $status,
            'next_attempt_at' => null,
            'lease_expires_at' => null,
            'completed_at' => now(),
        ])->save();

        return $delivery;
    }

    /**
     * Any success ends a run of failures. A test does not count either way.
     */
    private function recordSuccess(WebhookEndpoint $endpoint, WebhookDelivery $delivery): void
    {
        if ($delivery->isTest()) {
            return;
        }

        WebhookEndpoint::query()->whereKey($endpoint->id)->update([
            'consecutive_failures' => 0,
            'failing_since' => null,
            'warned_at' => null,
            'last_success_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function recordFailure(WebhookEndpoint $endpoint): void
    {
        WebhookEndpoint::query()->whereKey($endpoint->id)->increment('consecutive_failures', 1, ['last_failure_at' => now()]);

        // Only the first failure of a run sets the start of the run.
        WebhookEndpoint::query()->whereKey($endpoint->id)->whereNull('failing_since')->update(['failing_since' => now()]);
    }

    private function notify(WebhookEndpoint $endpoint, bool $disabled): void
    {
        try {
            $people = User::query()
                ->whereHas('teamMemberships', fn ($query) => $query
                    ->where('team_id', $endpoint->team_id)
                    ->whereIn('role', [TeamRole::Owner->value, TeamRole::Admin->value]))
                ->get();

            Notification::send($people, new WebhookEndpointFailingNotification($endpoint, $disabled));
        } catch (Throwable $e) {
            // An email that cannot be sent must not undo what was decided about the endpoint.
            report($e);
        }
    }

    /**
     * Seconds an endpoint asked us to wait, from `Retry-After` on a 429 or
     * 503 (a number of seconds or a date). Null when it did not ask.
     */
    private static function retryAfter(?Response $response): ?int
    {
        if ($response === null || ! in_array($response->status(), [429, 503], true)) {
            return null;
        }

        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $time = strtotime($value);

        return $time === false ? null : max(0, $time - time());
    }

    private static function connectionError(ConnectionException $e): string
    {
        $message = Str::lower($e->getMessage());

        return match (true) {
            Str::contains($message, ['timed out', 'timeout', 'curl error 28']) => 'timeout',
            Str::contains($message, ['ssl', 'tls', 'certificate', 'curl error 35', 'curl error 60']) => 'tls_error',
            Str::contains($message, ['could not resolve', 'curl error 6:']) => 'dns_error',
            default => 'connection_failed',
        };
    }

    /**
     * The start of an answer, cut on a character boundary.
     */
    private static function excerpt(string $body): ?string
    {
        if ($body === '') {
            return null;
        }

        // Postgres text cannot hold a NUL byte.
        return mb_strcut(str_replace("\0", '', mb_scrub($body, 'UTF-8')), 0, DeliveryPolicy::excerptBytes(), 'UTF-8');
    }
}
