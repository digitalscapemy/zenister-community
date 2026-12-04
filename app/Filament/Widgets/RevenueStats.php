<?php

namespace App\Filament\Widgets;

use App\Billing\Money;
use App\Billing\RevenueReport;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Revenue at a glance: what the paying workspaces are worth a month, how
 * many there are on which plan, and what went wrong this month. The sums
 * are made in App\Billing\RevenueReport.
 */
class RevenueStats extends StatsOverviewWidget
{
    protected static ?int $sort = -10;

    protected ?string $heading = 'Revenue';

    protected ?string $description = 'Paying workspaces only: a plan given by hand or a trial is not counted. MRR is the list price before coupons and tax, a yearly plan counted as a twelfth.';

    protected ?string $pollingInterval = '60s';

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $report = app(RevenueReport::class)->summary();

        $mrr = [];

        foreach ($report['mrr'] as $currency => $minor) {
            $mrr[] = Stat::make("MRR ({$currency})", Money::format($minor, $currency))
                ->description('Monthly recurring revenue')
                ->color('success');
        }

        if ($mrr === []) {
            $mrr[] = Stat::make('MRR', Money::format(0, (string) (config('billing.currencies.0') ?? 'MYR')))
                ->description('No paying workspace yet');
        }

        $byPlan = implode(', ', array_map(
            fn (array $row): string => "{$row['plan']} {$row['count']}",
            $report['by_plan'],
        ));

        return [
            ...$mrr,
            Stat::make('Active subscriptions', number_format($report['paying']))
                ->description($byPlan !== '' ? $byPlan : 'None yet')
                ->url(SubscriptionResource::getUrl()),
            Stat::make('Trials', number_format($report['trials']))
                ->description('Running now, not paying yet'),
            Stat::make("Churn in {$report['month']}", number_format($report['churned']))
                ->description(implode(', ', array_filter([
                    $report['churn_rate'] !== null ? "{$report['churn_rate']}% of those paying when the month began" : null,
                    "{$report['canceling']} set to end at their period end",
                ])))
                ->color($report['churned'] > 0 ? 'warning' : 'gray'),
            Stat::make("Failed payments in {$report['month']}", number_format($report['failed_payments']))
                ->description("{$report['past_due']} ".($report['past_due'] === 1 ? 'workspace is' : 'workspaces are').' past due now')
                ->color($report['failed_payments'] > 0 || $report['past_due'] > 0 ? 'danger' : 'gray')
                ->url(PaymentResource::getUrl()),
        ];
    }
}
