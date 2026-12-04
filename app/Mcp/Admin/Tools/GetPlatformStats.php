<?php

namespace App\Mcp\Admin\Tools;

use App\Billing\Money;
use App\Billing\RevenueReport;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Enums\AdminRole;
use App\Enums\UserStatus;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\BlogPost;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetPlatformStats extends AdminTool
{
    protected string $name = 'get_platform_stats';

    protected string $title = 'Platform stats';

    protected string $description = 'The admin dashboard in one call: users (and how many are suspended or superadmins), workspaces, enabled connectors, blog posts, and revenue (MRR per currency, paying workspaces by plan, trials, churn and failed payments this month). MRR is the list price of paying subscriptions before coupons and tax; a yearly plan counts as a twelfth. Start here.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $apps = app(ConnectorApps::class);
        $platforms = app(ConnectorCatalog::class)->platforms();
        $report = app(RevenueReport::class)->summary();

        $mrr = [];

        foreach ($report['mrr'] as $currency => $minor) {
            $mrr[$currency] = ['minor' => $minor, 'formatted' => Money::format($minor, $currency)];
        }

        $data = [
            'users' => [
                'total' => User::query()->count(),
                'suspended' => User::query()->where('status', UserStatus::Suspended->value)->count(),
                'superadmins' => User::query()->where('admin_role', AdminRole::Superadmin->value)->count(),
                'new_last_30_days' => User::query()->where('created_at', '>=', now()->subDays(30))->count(),
            ],
            'workspaces' => [
                'total' => Team::query()->count(),
                'new_last_30_days' => Team::query()->where('created_at', '>=', now()->subDays(30))->count(),
            ],
            'connectors' => [
                'enabled' => count(array_filter($platforms, fn (string $platform): bool => $apps->isEnabled($platform))),
                'total' => count($platforms),
            ],
            'blog_posts' => [
                'published' => BlogPost::query()->live()->count(),
                'scheduled' => BlogPost::query()->where('published_at', '>', now())->count(),
                'drafts' => BlogPost::query()->whereNull('published_at')->count(),
            ],
            'revenue' => [
                'month' => $report['month'],
                'mrr' => $mrr,
                'paying_workspaces' => $report['paying'],
                'by_plan' => $report['by_plan'],
                'trials' => $report['trials'],
                'canceling_at_period_end' => $report['canceling'],
                'churned_this_month' => $report['churned'],
                'churn_rate_percent' => $report['churn_rate'],
                'failed_payments_this_month' => $report['failed_payments'],
                'past_due' => $report['past_due'],
            ],
        ];

        $mrrText = $mrr === [] ? 'no MRR yet' : 'MRR '.implode(', ', array_column($mrr, 'formatted'));

        return $this->ok("{$data['users']['total']} users, {$data['workspaces']['total']} workspaces, {$report['paying']} paying, {$mrrText}.", $data);
    }
}
