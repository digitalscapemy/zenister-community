<?php

namespace App\Mcp\Tools;

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Models\Channel;
use App\Posts\ScheduleTime;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetWorkspace extends ZenisterTool
{
    protected string $name = 'get_workspace';

    protected string $title = 'Get workspace';

    protected string $description = 'The workspace this connection acts in: its timezone, the time right now, the user\'s role and what it allows, the scopes of this connection, and the plan with how much of it is used. Call this first, and before working out a time to schedule at.';

    protected string $scope = Scopes::WORKSPACE_READ;

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $team = $context->team;
        $timezone = ScheduleTime::zone($team);
        $now = CarbonImmutable::now()->utc();
        $summary = app(Entitlements::class)->for($team)->summary();
        $role = $context->user->teamRole($team);

        return $this->ok("{$team->name}, timezone {$timezone}. The user is ".($role?->label() ?? 'a member').' here.', [
            'id' => $team->id,
            'name' => $team->name,
            'timezone' => $timezone,
            'now' => $now->toIso8601String(),
            'local_time' => Compact::local($now->toIso8601String(), $timezone),
            'user' => ['name' => $context->user->name, 'role' => $role?->value],
            'can' => [
                'write_drafts' => $context->allows(TeamPermission::DraftPosts),
                'schedule_and_publish' => $context->allows(TeamPermission::PublishPosts),
                'upload_media' => $context->allows(TeamPermission::UploadMedia),
                'manage_channels' => $context->allows(TeamPermission::ConnectChannels),
            ],
            'scopes' => Scopes::onlyGrantable($context->scopes),
            'connected_channels' => Channel::query()->where('team_id', $team->id)->connected()->count(),
            'plan' => $summary['plan'] === null ? null : [
                'key' => $summary['plan']['key'],
                'name' => $summary['plan']['name'],
                // How far back insights go; null = no limit. A ceiling, so not under `usage`.
                'insights_history_days' => $summary['limits'][Limit::InsightsHistoryDays->apiName()]['allowed'] ?? null,
            ],
            'usage_period' => $summary['period'],
            // What is counted against the plan.
            'usage' => array_intersect_key($summary['limits'], array_flip(array_map(
                fn (Limit $limit) => $limit->apiName(),
                array_filter(Limit::cases(), fn (Limit $limit) => $limit->tracksUsage()),
            ))),
        ]);
    }
}
