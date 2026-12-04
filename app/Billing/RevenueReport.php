<?php

namespace App\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The numbers on the admin dashboard: what the paying workspaces are worth
 * a month, how many there are, and what went wrong this month.
 *
 * "Paying" is a subscription a gateway bills (not a plan given by hand, not
 * a trial) that is active or past due. Money is never added up across
 * currencies: every sum is per currency.
 */
class RevenueReport
{
    /**
     * @return array{
     *     month: string,
     *     mrr: array<string, int>,
     *     paying: int,
     *     by_plan: list<array{plan: string, count: int}>,
     *     trials: int,
     *     canceling: int,
     *     churned: int,
     *     churn_rate: string|null,
     *     failed_payments: int,
     *     past_due: int,
     * }
     */
    public function summary(?DateTimeInterface $at = null): array
    {
        $now = CarbonImmutable::instance($at ?? now())->setTimezone((string) config('app.timezone'));
        $monthStart = $now->startOfMonth();

        $paying = (int) $this->paying()->count();
        $churned = $this->churned($monthStart, $now);

        // Of the workspaces that were paying when the month began.
        $payingAtStart = (int) DB::table('subscriptions')
            ->where('gateway', '!=', 'manual')
            ->where('status', '!=', SubscriptionStatus::Trialing->value)
            ->where('created_at', '<', $monthStart)
            ->where(fn (Builder $query) => $query->whereNull('ended_at')->orWhere('ended_at', '>=', $monthStart))
            ->distinct()
            ->count('team_id');

        return [
            'month' => $now->format('F Y'),
            'mrr' => $this->mrr(),
            'paying' => $paying,
            'by_plan' => $this->byPlan(),
            'trials' => (int) DB::table('subscriptions')
                ->where('status', SubscriptionStatus::Trialing->value)
                ->count(),
            'canceling' => (int) $this->paying()->where('cancel_at_period_end', true)->count(),
            'churned' => $churned,
            'churn_rate' => $payingAtStart > 0
                ? rtrim(rtrim(number_format(min(100, $churned / $payingAtStart * 100), 1, '.', ''), '0'), '.')
                : null,
            'failed_payments' => (int) DB::table('payments')
                ->where('status', PaymentStatus::Failed->value)
                ->whereBetween('created_at', [$monthStart, $now])
                ->count(),
            'past_due' => (int) $this->paying()->where('status', SubscriptionStatus::PastDue->value)->count(),
        ];
    }

    /**
     * Monthly recurring revenue per currency, in minor units: the list
     * price of every paying subscription, a yearly price counted as a
     * twelfth. Before coupons and tax.
     *
     * @return array<string, int>
     */
    public function mrr(): array
    {
        $rows = $this->paying()
            ->join('plan_prices', 'plan_prices.id', '=', 'subscriptions.plan_price_id')
            ->groupBy('plan_prices.currency', 'plan_prices.interval')
            ->selectRaw('plan_prices.currency as currency, plan_prices."interval" as billing_interval, sum(plan_prices.amount_minor) as total')
            ->get();

        $mrr = [];

        foreach ($rows as $row) {
            $currency = strtoupper((string) $row->currency);
            $total = (int) $row->total;

            $mrr[$currency] = ($mrr[$currency] ?? 0) + ($row->billing_interval === 'year' ? Money::ratio($total, 1, 12) : $total);
        }

        ksort($mrr);

        return $mrr;
    }

    /**
     * Paying subscriptions per plan, the biggest plan first.
     *
     * @return list<array{plan: string, count: int}>
     */
    public function byPlan(): array
    {
        $rows = $this->paying()
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->groupBy('plans.id', 'plans.name', 'plans.tier', 'plans.sort')
            ->orderByDesc('plans.tier')
            ->orderBy('plans.sort')
            ->selectRaw('plans.name as plan, count(*) as total')
            ->get();

        $plans = [];

        foreach ($rows as $row) {
            $plans[] = ['plan' => (string) $row->plan, 'count' => (int) $row->total];
        }

        return $plans;
    }

    /**
     * Workspaces that stopped paying in the period: a paid subscription
     * ended and no other paid one took its place (a change of gateway or a
     * plan given by an admin is not a loss).
     */
    private function churned(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) DB::table('subscriptions as ended')
            ->where('ended.gateway', '!=', 'manual')
            ->whereIn('ended.status', array_column(SubscriptionStatus::ended(), 'value'))
            ->whereBetween('ended.ended_at', [$from, $to])
            ->whereNotExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from('subscriptions as live')
                ->whereColumn('live.team_id', 'ended.team_id')
                ->where('live.gateway', '!=', 'manual')
                ->whereNotIn('live.status', array_column(SubscriptionStatus::ended(), 'value')))
            ->distinct()
            ->count('ended.team_id');
    }

    private function paying(): Builder
    {
        return DB::table('subscriptions')
            ->where('subscriptions.gateway', '!=', 'manual')
            ->whereIn('subscriptions.status', [SubscriptionStatus::Active->value, SubscriptionStatus::PastDue->value]);
    }
}
