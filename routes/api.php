<?php

use App\Api\ApiScope;
use App\Api\Middleware\AuthenticateApiKey;
use App\Api\Middleware\Idempotency;
use App\Api\Middleware\RequireFeature;
use App\Api\Middleware\RequireScope;
use App\Api\Middleware\StartApiRequest;
use App\Api\Middleware\ThrottleApi;
use App\Api\Problems\ProblemFactory;
use App\Entitlements\Feature;
use App\Enums\TeamPermission;
use App\Http\Controllers\Api\V1\BatchController;
use App\Http\Controllers\Api\V1\ChannelController;
use App\Http\Controllers\Api\V1\ConnectLinkController;
use App\Http\Controllers\Api\V1\FlowController;
use App\Http\Controllers\Api\V1\InsightsController;
use App\Http\Controllers\Api\V1\InviteController;
use App\Http\Controllers\Api\V1\MediaController;
use App\Http\Controllers\Api\V1\MediaUploadLinkController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\PostController;
use App\Http\Controllers\Api\V1\PostTargetController;
use App\Http\Controllers\Api\V1\QueueSlotController;
use App\Http\Controllers\Api\V1\SavedReplyController;
use App\Http\Controllers\Api\V1\SeriesController;
use App\Http\Controllers\Api\V1\SourceController;
use App\Http\Controllers\Api\V1\ThreadController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Tenancy\ScopeRequestToWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public API, version 1 (docs/API.md)
|--------------------------------------------------------------------------
|
| Served under /api/v1 (see bootstrap/app.php). One credential = one
| workspace, so no path has a workspace in it.
|
| Every route passes, in this order:
|   StartApiRequest      the request ID, JSON only, errors as problem+json
|   AuthenticateApiKey   `Authorization: Bearer zen_live_…`
|   ScopeRequestToWorkspace  model queries see the key's workspace only
|   ThrottleApi          rate limit and monthly quota, `RateLimit-*` headers
|   RequireScope         the scope the endpoint needs, and the permission
|                        the key's member must have
|   RequireFeature       the plan gate of the Inbox and of Insights
|   Idempotency          `Idempotency-Key` on POST
|
| What a test key (`zen_test_…`) may not do is refused in the controllers:
| only posts and media have a test copy; everything else is real, so a test
| key reads it and never changes it (`403 live_key_required`).
|
| IDs in paths are public IDs (`post_…`); each controller looks them up
| inside the key's workspace. Nothing is bound to a model here.
|
*/

// The OpenAPI document of everything below. Public: no key, no limit.
Route::get('openapi.yaml', OpenApiController::class)->middleware(StartApiRequest::class);

// ScopeRequestToWorkspace: every query on a workspace-owned model is confined to the key's workspace.
Route::middleware([StartApiRequest::class, AuthenticateApiKey::class, ScopeRequestToWorkspace::class.':api', ThrottleApi::class])->group(function () {
    // Idempotency comes after the scope check: a stored response is never played to a key that may not make the request.
    $scope = fn (ApiScope $scope, ?TeamPermission $permission = null, ?Feature $feature = null) => [
        RequireScope::using($scope, $permission),
        ...($feature === null ? [] : [RequireFeature::using($feature)]),
        Idempotency::class,
    ];

    // 4.1 Workspace & usage
    Route::middleware($scope(ApiScope::WorkspaceRead))->group(function () {
        Route::get('workspace', [WorkspaceController::class, 'show']);
        Route::get('usage', [WorkspaceController::class, 'usage']);
    });

    // 4.2 Members and invitations. What a role may hand out is decided by App\Api\Members\MemberAdmin.
    Route::middleware($scope(ApiScope::MembersRead, TeamPermission::ViewMembers))->group(function () {
        Route::get('members', [MemberController::class, 'index']);
        Route::get('invites', [InviteController::class, 'index']);
    });

    Route::patch('members/{member}', [MemberController::class, 'update'])->middleware($scope(ApiScope::MembersWrite, TeamPermission::UpdateMember));
    Route::delete('members/{member}', [MemberController::class, 'destroy'])->middleware($scope(ApiScope::MembersWrite, TeamPermission::RemoveMember));
    Route::post('invites', [InviteController::class, 'store'])->middleware($scope(ApiScope::MembersWrite, TeamPermission::CreateInvitation));
    Route::delete('invites/{invite}', [InviteController::class, 'destroy'])->middleware($scope(ApiScope::MembersWrite, TeamPermission::CancelInvitation));

    // 4.3 Channels
    Route::middleware($scope(ApiScope::ChannelsRead, TeamPermission::ViewChannels))->group(function () {
        Route::get('channels', [ChannelController::class, 'index']);
        Route::get('channels/{channel}', [ChannelController::class, 'show']);
        Route::get('channels/{channel}/health', [ChannelController::class, 'health']);
        Route::get('channels/{channel}/options', [ChannelController::class, 'options']);
    });

    Route::middleware($scope(ApiScope::ChannelsWrite, TeamPermission::ConnectChannels))->group(function () {
        Route::post('channels/{channel}/pause', [ChannelController::class, 'pause']);
        Route::post('channels/{channel}/resume', [ChannelController::class, 'resume']);
        Route::post('channels/{channel}/check', [ChannelController::class, 'check']);
        Route::delete('channels/{channel}', [ChannelController::class, 'destroy']);
        // A link where a signed-in member connects a platform. It carries nothing of the key.
        Route::post('connect_links', [ConnectLinkController::class, 'store']);
    });

    // 4.4 Media
    Route::middleware($scope(ApiScope::MediaWrite, TeamPermission::UploadMedia))->group(function () {
        Route::post('media', [MediaController::class, 'store']);
        Route::post('media/{media}/complete', [MediaController::class, 'complete']);
    });

    Route::get('media/{media}', [MediaController::class, 'show'])->middleware($scope(ApiScope::MediaRead, TeamPermission::ViewPosts));

    // Hosted upload links: a page where a person drops files, without signing in.
    Route::post('media/upload_links', [MediaUploadLinkController::class, 'store'])->middleware($scope(ApiScope::MediaWrite, TeamPermission::UploadMedia));
    Route::get('media/upload_links/{upload_link}', [MediaUploadLinkController::class, 'show'])->middleware($scope(ApiScope::MediaRead, TeamPermission::ViewPosts));

    // 4.5 Posts
    Route::middleware($scope(ApiScope::PostsRead, TeamPermission::ViewPosts))->group(function () {
        Route::get('posts', [PostController::class, 'index']);
        Route::post('posts/validate', [PostController::class, 'preflight']);
        Route::get('posts/{post}', [PostController::class, 'show']);
    });

    // Who may only write drafts gets that far and no further: the actions decide (App\Posts\PostAccess).
    Route::middleware($scope(ApiScope::PostsWrite, TeamPermission::DraftPosts))->group(function () {
        Route::post('posts', [PostController::class, 'store']);
        Route::patch('posts/{post}', [PostController::class, 'update']);
        Route::delete('posts/{post}', [PostController::class, 'destroy']);
        Route::post('posts/{post}/publish', [PostController::class, 'publish']);
        Route::post('posts/{post}/retry', [PostController::class, 'retry']);
        Route::post('posts/{post}/duplicate', [PostController::class, 'duplicate']);
    });

    // 4.6 Post targets
    Route::get('post_targets', [PostTargetController::class, 'index'])->middleware($scope(ApiScope::PostsRead, TeamPermission::ViewPosts));
    Route::patch('post_targets/{target}', [PostTargetController::class, 'update'])->middleware($scope(ApiScope::PostsWrite, TeamPermission::DraftPosts));

    // 4.7 Batches
    Route::middleware($scope(ApiScope::PostsRead, TeamPermission::DraftPosts))->group(function () {
        Route::get('batches', [BatchController::class, 'index']);
        Route::get('batches/{batch}', [BatchController::class, 'show']);
        Route::get('batches/{batch}/rows', [BatchController::class, 'rows'])->middleware(ThrottleApi::class.':heavy');
    });

    Route::middleware($scope(ApiScope::PostsWrite, TeamPermission::DraftPosts))->group(function () {
        Route::post('batches', [BatchController::class, 'store'])->middleware(ThrottleApi::class.':batch_create');
        Route::delete('batches/{batch}', [BatchController::class, 'destroy']);
    });

    Route::post('batches/{batch}/schedule', [BatchController::class, 'schedule'])->middleware($scope(ApiScope::PostsWrite, TeamPermission::PublishPosts));

    // 4.8 Queue slots
    Route::middleware($scope(ApiScope::ChannelsRead, TeamPermission::ViewChannels))->group(function () {
        Route::get('channels/{channel}/queue_slots', [QueueSlotController::class, 'show']);
        Route::get('channels/{channel}/queue_slots/next', [QueueSlotController::class, 'next']);
    });

    Route::put('channels/{channel}/queue_slots', [QueueSlotController::class, 'update'])->middleware($scope(ApiScope::ChannelsWrite, TeamPermission::ConfigureChannels));

    // 4.9 Series (a series starts with `repeat` on POST /posts)
    Route::middleware($scope(ApiScope::PostsRead, TeamPermission::ViewPosts))->group(function () {
        Route::get('series', [SeriesController::class, 'index']);
        Route::get('series/{series}', [SeriesController::class, 'show']);
    });

    Route::patch('series/{series}', [SeriesController::class, 'update'])->middleware($scope(ApiScope::PostsWrite, TeamPermission::PublishPosts));

    // 4.10 Inbox (a plan feature)
    Route::middleware($scope(ApiScope::InboxRead, TeamPermission::ViewInbox, Feature::Inbox))->group(function () {
        Route::get('threads', [ThreadController::class, 'index']);
        // Only reads the platforms, so it sits with the reads (inbox:read).
        Route::post('threads/sync', [ThreadController::class, 'sync']);
        Route::get('threads/{thread}', [ThreadController::class, 'show']);
        Route::get('threads/{thread}/messages', [ThreadController::class, 'messages']);
        Route::get('saved_replies', [SavedReplyController::class, 'index']);
    });

    // Who may assign what to whom is decided by App\Actions\Inbox\UpdateThread.
    Route::patch('threads/{thread}', [ThreadController::class, 'update'])->middleware($scope(ApiScope::InboxWrite, TeamPermission::AssignInboxToSelf, Feature::Inbox));
    Route::post('threads/bulk', [ThreadController::class, 'bulk'])->middleware($scope(ApiScope::InboxWrite, TeamPermission::AssignInboxToSelf, Feature::Inbox));
    Route::post('threads/{thread}/messages', [ThreadController::class, 'reply'])->middleware($scope(ApiScope::InboxWrite, TeamPermission::ReplyInbox, Feature::Inbox));
    Route::post('threads/{thread}/notes', [ThreadController::class, 'note'])->middleware($scope(ApiScope::InboxWrite, TeamPermission::WriteInboxNotes, Feature::Inbox));

    Route::middleware($scope(ApiScope::InboxWrite, TeamPermission::ManageSavedReplies, Feature::Inbox))->group(function () {
        Route::post('saved_replies', [SavedReplyController::class, 'store']);
        Route::delete('saved_replies/{reply}', [SavedReplyController::class, 'destroy']);
    });

    // 4.11 Insights (a plan feature; the `heavy` bucket)
    Route::middleware([...$scope(ApiScope::InsightsRead, TeamPermission::ViewInsights, Feature::Insights), ThrottleApi::class.':heavy'])->group(function () {
        Route::get('insights/overview', [InsightsController::class, 'overview']);
        Route::get('insights/channels', [InsightsController::class, 'channels']);
        Route::get('insights/channels/{channel}', [InsightsController::class, 'channel']);
        Route::get('insights/posts', [InsightsController::class, 'posts']);
        Route::get('insights/best_times', [InsightsController::class, 'bestTimes']);
        // Also needs the member's permission to export; the controller asks.
        Route::get('insights/export', [InsightsController::class, 'export']);
    });

    // 4.12 Flows
    Route::middleware($scope(ApiScope::FlowsRead, TeamPermission::ViewFlows))->group(function () {
        Route::get('flows', [FlowController::class, 'index']);
        Route::get('flows/{flow}', [FlowController::class, 'show']);
        Route::get('flows/{flow}/runs', [FlowController::class, 'runs']);
        Route::get('sources', [SourceController::class, 'index']);
    });

    Route::middleware($scope(ApiScope::FlowsWrite, TeamPermission::ManageFlows))->group(function () {
        Route::post('flows', [FlowController::class, 'store']);
        Route::patch('flows/{flow}', [FlowController::class, 'update']);
        Route::delete('flows/{flow}', [FlowController::class, 'destroy']);
        Route::post('flows/{flow}/enable', [FlowController::class, 'enable']);
        Route::post('flows/{flow}/disable', [FlowController::class, 'disable']);

        // 4.13 Sources (feeds)
        Route::post('sources', [SourceController::class, 'store']);
        Route::delete('sources/{source}', [SourceController::class, 'destroy']);
    });

    // 4.14 Webhooks
    Route::middleware($scope(ApiScope::WebhooksRead, TeamPermission::ViewDeveloper))->group(function () {
        Route::get('webhooks', [WebhookController::class, 'index']);
        Route::get('webhooks/{webhook}', [WebhookController::class, 'show']);
        Route::get('webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries']);
    });

    Route::middleware($scope(ApiScope::WebhooksWrite, TeamPermission::ManageWebhooks))->group(function () {
        Route::post('webhooks', [WebhookController::class, 'store']);
        Route::patch('webhooks/{webhook}', [WebhookController::class, 'update']);
        Route::delete('webhooks/{webhook}', [WebhookController::class, 'destroy']);
        Route::post('webhooks/{webhook}/test', [WebhookController::class, 'test']);
        Route::post('webhooks/{webhook}/deliveries/{delivery}/redeliver', [WebhookController::class, 'redeliver']);
    });

    /*
    | EXTENSION POINT: a new endpoint goes inside this group, so it gets the
    | same key, limits and error format. Then give it a fragment under
    | app/Api/OpenApi/paths and run `php artisan api:openapi`:
    | tests/Feature/Api/OpenApiTest.php fails until docs/openapi.yaml has it.
    */
});

// Any other path under /api/v1.
Route::fallback(fn (Request $request) => ProblemFactory::make($request, 'route_not_found', 404, 'This path does not exist in the API.'))
    ->middleware(StartApiRequest::class);
