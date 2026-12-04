<?php

namespace App\Entitlements;

use App\Exceptions\FeatureNotInPlan;
use App\Exceptions\PlanLimitReached;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Team;
use App\Notifications\UsageNotices;
use App\Support\Cloud;
use App\Webhooks\WebhookEvents;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Entitlements of one team. Get it from `Entitlements::for($team)`.
 *
 * A value is looked up in this order, first hit wins:
 *   1. the team's override (set by an admin, may expire),
 *   2. on a self-hosted copy (App\Support\Cloud): unlimited,
 *   3. the plan of the team's live subscription,
 *   4. the default plan.
 * A key nobody defines is denied: limit 0, feature off.
 */
class TeamEntitlements
{
    /** Key holding the connectors a plan offers: "*" or a list of platforms. */
    public const CONNECTORS = 'connectors.allowed';

    private ?Subscription $subscription = null;

    private bool $subscriptionLoaded = false;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $layers = null;

    /** @var array<string, int> */
    private array $used = [];

    public function __construct(
        private Team $team,
        private Entitlements $entitlements,
        private UsageMeter $meter,
    ) {}

    /**
     * The team's live subscription, if it has one.
     */
    public function subscription(): ?Subscription
    {
        if (! $this->subscriptionLoaded) {
            $this->subscription = $this->team->subscriptions()->live()->with('plan')->latest()->first();
            $this->subscriptionLoaded = true;
        }

        return $this->subscription;
    }

    /**
     * The plan the team is on: its subscription's plan, else the default plan.
     */
    public function plan(): ?Plan
    {
        return $this->subscription()->plan ?? $this->entitlements->defaultPlan();
    }

    /**
     * Whether the team's plan includes a feature.
     */
    public function allows(Feature $feature): bool
    {
        return $this->value($feature->value, false) === true;
    }

    /**
     * Whether the team's plan offers a connector, by platform name.
     */
    public function allowsConnector(string $platform): bool
    {
        $allowed = $this->value(self::CONNECTORS, []);

        return $allowed === '*' || (is_array($allowed) && in_array($platform, $allowed, true));
    }

    /**
     * Whether the team's plan leaves a connector out, for a channel that is
     * already connected: its posts are held and its inbox and numbers are
     * not read (ConnectorRegistry::inPlan).
     *
     * Unlike `allowsConnector()` this is not true when there is nothing to
     * go by at all (no subscription, no default plan, no override): such an
     * installation is not set up yet, and nothing that is already connected
     * is stopped because of it.
     */
    public function excludesConnector(string $platform): bool
    {
        if ($this->allowsConnector($platform)) {
            return false;
        }

        return $this->plan() !== null || array_key_exists(self::CONNECTORS, $this->activeOverrides());
    }

    /**
     * The most the team may have, in the unit usage is counted in.
     * Null means unlimited.
     */
    public function limit(Limit $limit): ?int
    {
        $value = $this->value($limit->value, 0);

        if ($value === null) {
            return null;
        }

        return max(0, (int) $value) * $limit->unitMultiplier();
    }

    /**
     * Whether anything says how much of this the team may have: its plan,
     * the default plan or an override. A limit nobody defines reads as 0
     * (`limit()`), which stops new things from being added; it is not a
     * reason to pause what a workspace already has (PlanEnforcement).
     */
    public function defines(Limit $limit): bool
    {
        foreach ($this->layers() as $layer) {
            if (array_key_exists($limit->value, $layer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How much the team has used. For metered limits, `$at` is an instant
     * that picks the calendar month it falls in, in the workspace's
     * timezone; the default is the current month.
     */
    public function used(Limit $limit, ?DateTimeInterface $at = null): int
    {
        if ($at !== null) {
            return $this->meter->used($this->team, $limit, $at);
        }

        return $this->used[$limit->value] ??= $this->meter->used($this->team, $limit);
    }

    /**
     * How much is left before the limit. Null means unlimited.
     */
    public function remaining(Limit $limit, ?DateTimeInterface $at = null): ?int
    {
        $allowed = $this->limit($limit);

        return $allowed === null ? null : max(0, $allowed - $this->used($limit, $at));
    }

    /**
     * Make sure `$amount` more still fits within the limit.
     *
     * @throws PlanLimitReached
     */
    public function ensure(Limit $limit, int $amount = 1, ?DateTimeInterface $at = null): void
    {
        $allowed = $this->limit($limit);

        if ($allowed === null || $amount <= 0) {
            return;
        }

        $used = $this->used($limit, $at);

        if ($used + $amount > $allowed) {
            // Outbound webhook `usage.limit_reached`.
            app(WebhookEvents::class)->usageLimitReached($this->team->id, $limit, $used, $allowed);

            throw (new PlanLimitReached($limit, $used, $allowed))->forTeam($this->team);
        }
    }

    /**
     * Make sure the team's plan includes a feature.
     *
     * @throws FeatureNotInPlan
     */
    public function ensureFeature(Feature $feature): void
    {
        if (! $this->allows($feature)) {
            throw (new FeatureNotInPlan($feature))->forTeam($this->team);
        }
    }

    /**
     * Check and consume a metered limit in one atomic step, e.g. one per
     * target channel when a post is scheduled.
     *
     * @throws PlanLimitReached
     */
    public function reserve(Limit $limit, int $amount = 1, ?DateTimeInterface $at = null): void
    {
        $this->assertMetered($limit);

        $allowed = $this->limit($limit);

        if (! $this->meter->reserve($this->team, $limit, $amount, $allowed, $at)) {
            $used = $this->meter->used($this->team, $limit, $at);

            // Outbound webhook `usage.limit_reached`.
            app(WebhookEvents::class)->usageLimitReached($this->team->id, $limit, $used, (int) $allowed);

            throw (new PlanLimitReached($limit, $used, (int) $allowed))->forTeam($this->team);
        }

        unset($this->used[$limit->value]);

        // "80% used", once per limit and month.
        app(UsageNotices::class)->afterReserve($this->team, $limit, $allowed, $at);
    }

    /**
     * Give back a reservation, e.g. a scheduled target returned to draft.
     */
    public function release(Limit $limit, int $amount = 1, ?DateTimeInterface $at = null): void
    {
        $this->assertMetered($limit);

        $this->meter->release($this->team, $limit, $amount, $at);

        unset($this->used[$limit->value]);
    }

    /**
     * Read-only overview for the UI and `GET /usage`.
     *
     * @return array{
     *     plan: array{key: string, name: string, status: string|null, trial_ends_at: string|null, current_period_ends_at: string|null}|null,
     *     period: array{from: string, to: string},
     *     limits: array<string, array{used: int, allowed: int|null, remaining: int|null}>,
     *     features: array<string, bool>,
     * }
     */
    public function summary(): array
    {
        $plan = $this->plan();
        $subscription = $this->subscription();

        $limits = [];

        foreach (Limit::cases() as $limit) {
            $limits[$limit->apiName()] = [
                'used' => $this->used($limit),
                'allowed' => $this->limit($limit),
                'remaining' => $this->remaining($limit),
            ];
        }

        $features = [];

        foreach (Feature::cases() as $feature) {
            $features[$feature->apiName()] = $this->allows($feature);
        }

        return [
            'plan' => $plan === null ? null : [
                'key' => $plan->key,
                'name' => $plan->name,
                'status' => $subscription?->status->value,
                'trial_ends_at' => $subscription?->trial_ends_at?->toIso8601String(),
                'current_period_ends_at' => $subscription?->current_period_end?->toIso8601String(),
            ],
            'period' => [
                'from' => $this->meter->periodStart(team: $this->team),
                'to' => $this->meter->periodEnd(team: $this->team)->toDateString(),
            ],
            'limits' => $limits,
            'features' => $features,
        ];
    }

    /**
     * Look a key up through the layers; `$default` when nobody defines it.
     */
    private function value(string $key, mixed $default): mixed
    {
        foreach ($this->layers() as $layer) {
            if (array_key_exists($key, $layer)) {
                return $layer[$key];
            }
        }

        return $default;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function layers(): array
    {
        return $this->layers ??= [
            $this->activeOverrides(),
            // Self-hosted: no plan limits. An admin override above still applies.
            Cloud::selfHosted() ? self::unlimited() : [],
            $this->subscription()?->plan->entitlements ?? [],
            $this->entitlements->defaultPlan()->entitlements ?? [],
        ];
    }

    /**
     * Every limit unlimited, every feature on, every connector offered.
     *
     * @return array<string, mixed>
     */
    public static function unlimited(): array
    {
        $layer = [self::CONNECTORS => '*'];

        foreach (Limit::cases() as $limit) {
            $layer[$limit->value] = null;
        }

        foreach (Feature::cases() as $feature) {
            $layer[$feature->value] = true;
        }

        return $layer;
    }

    /**
     * Overrides that have not expired, flattened to key => value.
     *
     * @return array<string, mixed>
     */
    private function activeOverrides(): array
    {
        $active = [];

        foreach ($this->team->limit_overrides ?? [] as $key => $override) {
            if (! is_array($override) || ! array_key_exists('value', $override)) {
                continue;
            }

            $expiresAt = $override['expires_at'] ?? null;

            if (is_string($expiresAt) && Carbon::parse($expiresAt)->isPast()) {
                continue;
            }

            $active[$key] = $override['value'];
        }

        return $active;
    }

    private function assertMetered(Limit $limit): void
    {
        if (! $limit->isMetered()) {
            throw new LogicException("Limit [{$limit->value}] is counted from existing records and cannot be reserved.");
        }
    }
}
