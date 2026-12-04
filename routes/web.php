<?php

use App\Enums\SocialProvider;
use App\Http\Controllers\Api\Hosted\ConnectLinkController;
use App\Http\Controllers\Api\Hosted\UploadLinkController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Channels\AccountSelectionController;
use App\Http\Controllers\Channels\ChannelController;
use App\Http\Controllers\Channels\ConnectController;
use App\Http\Controllers\Channels\QueueSlotController;
use App\Http\Controllers\Flows\FlowController;
use App\Http\Controllers\Flows\SourceController;
use App\Http\Controllers\Inbox\InboxPageController;
use App\Http\Controllers\Inbox\SavedReplyController;
use App\Http\Controllers\Inbox\ThreadController;
use App\Http\Controllers\Inbox\ThreadMessageController;
use App\Http\Controllers\Insights\InsightsController;
use App\Http\Controllers\Media\MediaController;
use App\Http\Controllers\Notifications\NotificationController;
use App\Http\Controllers\Onboarding\OnboardingController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\Posts\BatchController;
use App\Http\Controllers\Posts\BatchPageController;
use App\Http\Controllers\Posts\ComposerPageController;
use App\Http\Controllers\Posts\PostController;
use App\Http\Controllers\Posts\SeriesController;
use App\Http\Controllers\Settings\NotificationPreferencesController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Middleware\EnsureTeamMembership;
use App\Support\Cloud;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// ---------------------------------------------------------------------------
// Public site and onboarding (begin). Landing, pricing, legal and trust pages,
// what crawlers ask for, and the guided start on Plan (JSON).
// ---------------------------------------------------------------------------
if (Cloud::installed()) {
    // The hosted edition's marketing site, blog and crawler files (cloud/routes/site.php).
    require base_path('cloud/routes/site.php');
} else {
    // Self-hosted: no marketing site. The start page is the app (guests are
    // sent to sign in), and the legal links go where the operator says.
    Route::middleware('throttle:240,1')->group(function () {
        Route::get('/', fn () => redirect()->route('plan'))->name('home');
        Route::get('privacy', fn () => config('zenister.legal.privacy_url')
            ? redirect()->away(config('zenister.legal.privacy_url'))
            : abort(404))->name('privacy');
        Route::get('terms', fn () => config('zenister.legal.terms_url')
            ? redirect()->away(config('zenister.legal.terms_url'))
            : abort(404))->name('terms');
        Route::get('robots.txt', fn () => response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']))->name('robots');
    });
}

Route::prefix('onboarding')->name('onboarding.')->middleware(['auth', 'verified', 'throttle:60,1'])->group(function () {
    Route::get('/', [OnboardingController::class, 'show'])->name('show');
    Route::patch('workspace', [OnboardingController::class, 'workspace'])->name('workspace');
    Route::post('skip', [OnboardingController::class, 'skip'])->name('skip');
    Route::post('finish', [OnboardingController::class, 'finish'])->name('finish');
});
// ---------------------------------------------------------------------------
// Public site and onboarding (end).
// ---------------------------------------------------------------------------

// Google and GitHub sign-in. Any other provider name is a 404, and so is a
// provider that is switched off in /admin, Integrations.
Route::prefix('auth/{provider}')
    ->whereIn('provider', array_column(SocialProvider::cases(), 'value'))
    ->group(function () {
        Route::get('redirect', [SocialAuthController::class, 'redirect'])
            ->middleware(['guest', 'throttle:20,1'])
            ->name('social.redirect');
        Route::get('callback', [SocialAuthController::class, 'callback'])
            ->middleware('throttle:20,1')
            ->name('social.callback');
    });

Route::prefix('app')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->group(function () {
        Route::get('plan', PlanController::class)->name('plan');
        Route::get('inbox', InboxPageController::class)->name('inbox');

        // The inbox as JSON, for the Inbox screen: threads, one conversation, replies, notes,
        // actions on a message and saved replies. Who may do what is decided in App\Actions\Inbox.
        Route::prefix('inbox')->name('inbox.')->group(function () {
            Route::get('threads', [ThreadController::class, 'index'])->name('threads.index');
            Route::post('sync', [ThreadController::class, 'sync'])->middleware('throttle:6,1')->name('sync');
            Route::post('threads/bulk', [ThreadController::class, 'bulk'])->middleware('throttle:60,1')->name('threads.bulk');
            Route::get('threads/{thread}', [ThreadController::class, 'show'])->name('threads.show');
            Route::patch('threads/{thread}', [ThreadController::class, 'update'])->name('threads.update');
            Route::post('threads/{thread}/read', [ThreadController::class, 'read'])->name('threads.read');
            Route::post('threads/{thread}/replies', [ThreadMessageController::class, 'reply'])->middleware('throttle:60,1')->name('threads.reply');
            Route::post('threads/{thread}/notes', [ThreadMessageController::class, 'note'])->middleware('throttle:60,1')->name('threads.note');
            Route::post('threads/{thread}/messages/{message}/retry', [ThreadMessageController::class, 'retry'])->middleware('throttle:30,1')->name('messages.retry');
            Route::post('threads/{thread}/messages/{message}/actions', [ThreadMessageController::class, 'act'])->middleware('throttle:60,1')->name('messages.act');
            Route::get('saved-replies', [SavedReplyController::class, 'index'])->name('saved-replies.index');
            Route::post('saved-replies', [SavedReplyController::class, 'store'])->middleware('throttle:60,1')->name('saved-replies.store');
            Route::put('saved-replies/{reply}', [SavedReplyController::class, 'update'])->middleware('throttle:60,1')->name('saved-replies.update');
            Route::delete('saved-replies/{reply}', [SavedReplyController::class, 'destroy'])->name('saved-replies.destroy');
        });
        Route::get('insights', [InsightsController::class, 'show'])->name('insights');
        // The current view as CSV, and "Refresh now" (JSON).
        Route::get('insights/export.csv', [InsightsController::class, 'csv'])->middleware('throttle:30,1')->name('insights.csv');
        Route::post('insights/refresh', [InsightsController::class, 'refresh'])->middleware('throttle:20,1')->name('insights.refresh');
        // One post for the detail drawer, and "use these best times as queue slots" (JSON).
        Route::get('insights/posts/{target}', [InsightsController::class, 'post'])->name('insights.post');
        Route::post('insights/best-time/slots', [InsightsController::class, 'slots'])->middleware('throttle:30,1')->name('insights.slots');
        Route::get('flows', [FlowController::class, 'index'])->name('flows');

        // Flows: the builder's saves, on/off, the run history (JSON), and the feeds.
        Route::prefix('flows')->name('flows.')->group(function () {
            Route::post('/', [FlowController::class, 'store'])->middleware('throttle:60,1')->name('store');
            Route::post('sources', [SourceController::class, 'store'])->middleware('throttle:20,1')->name('sources.store');
            Route::post('sources/{source}/check', [SourceController::class, 'check'])->middleware('throttle:20,1')->name('sources.check');
            Route::delete('sources/{source}', [SourceController::class, 'destroy'])->name('sources.destroy');
            Route::put('{flow}', [FlowController::class, 'update'])->middleware('throttle:60,1')->name('update');
            Route::delete('{flow}', [FlowController::class, 'destroy'])->name('destroy');
            Route::post('{flow}/enable', [FlowController::class, 'enable'])->name('enable');
            Route::post('{flow}/disable', [FlowController::class, 'disable'])->name('disable');
            Route::post('{flow}/duplicate', [FlowController::class, 'duplicate'])->middleware('throttle:30,1')->name('duplicate');
            Route::get('{flow}/runs', [FlowController::class, 'runs'])->name('runs');
            // "Test run" and "Retry" on a failed run (JSON).
            Route::post('{flow}/test', [FlowController::class, 'test'])->middleware('throttle:30,1')->name('test');
            Route::post('{flow}/runs/{run}/retry', [FlowController::class, 'retry'])->middleware('throttle:30,1')->name('runs.retry');
        });
        Route::get('channels', [ChannelController::class, 'index'])->name('channels');

        Route::prefix('channels')->name('channels.')->group(function () {
            // Start connecting a platform (forms finish here; OAuth answers with the sign-in address).
            Route::post('connect/{platform}', [ConnectController::class, 'store'])->middleware('throttle:20,1')->name('connect');
            Route::post('connect/{platform}/verify', [ConnectController::class, 'verify'])->middleware('throttle:30,1')->name('connect.verify');
            Route::delete('connect/{platform}', [ConnectController::class, 'cancel'])->name('connect.cancel');

            // A sign-in that returned several accounts: choose which become channels.
            Route::get('choose/{selection}', [AccountSelectionController::class, 'show'])->name('choose');
            Route::post('choose/{selection}', [AccountSelectionController::class, 'store'])->middleware('throttle:20,1')->name('choose.store');
            Route::delete('choose/{selection}', [AccountSelectionController::class, 'destroy'])->name('choose.cancel');

            // The choices of a platform option, for the composer (JSON).
            Route::get('{channel}/resources/{kind}', [ChannelController::class, 'resources'])
                ->where('kind', '[a-z_]{1,40}')->middleware('throttle:60,1')->name('resources');
            Route::post('{channel}/pause', [ChannelController::class, 'pause'])->name('pause');
            Route::post('{channel}/resume', [ChannelController::class, 'resume'])->name('resume');
            Route::post('{channel}/check', [ChannelController::class, 'check'])->middleware('throttle:20,1')->name('check');

            // Queue slots (JSON): a channel's weekly slots, and the next free slot for the composer.
            Route::get('queue/preview', [QueueSlotController::class, 'preview'])->name('queue.preview');
            Route::get('{channel}/queue-slots', [QueueSlotController::class, 'show'])->name('queue-slots.show');
            Route::put('{channel}/queue-slots', [QueueSlotController::class, 'update'])->middleware('throttle:60,1')->name('queue-slots.update');
            Route::get('{channel}/queue-slots/next', [QueueSlotController::class, 'next'])->name('queue-slots.next');
            Route::delete('{channel}', [ChannelController::class, 'destroy'])->name('destroy');
        });
    });

// The workspace media library, as JSON for the media picker and the composer.
// The signed addresses files are uploaded to and served from on the local
// disk are in routes/media.php.
Route::prefix('app/media')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->name('media.')
    ->group(function () {
        Route::get('/', [MediaController::class, 'index'])->name('index');
        Route::post('/', [MediaController::class, 'store'])->middleware('throttle:240,1')->name('store');
        Route::get('{media}', [MediaController::class, 'show'])->name('show');
        Route::post('{media}/complete', [MediaController::class, 'complete'])->name('complete');
        Route::patch('{media}', [MediaController::class, 'update'])->name('update');
        Route::delete('{media}', [MediaController::class, 'destroy'])->name('destroy');
    });

// Posts: JSON for the composer and the Plan screen (list, calendar), and the
// actions on a post. Who may do what is decided in App\Actions\Posts.
Route::prefix('app/posts')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->name('posts.')
    ->group(function () {
        Route::get('/', [PostController::class, 'index'])->name('index');
        Route::get('composer', [PostController::class, 'composer'])->name('composer');
        Route::get('calendar', [PostController::class, 'calendar'])->name('calendar');
        // The composer's two pages (Inertia). Everything they do goes through the JSON routes here.
        Route::get('new', [ComposerPageController::class, 'create'])->name('create');
        Route::get('{post}/edit', [ComposerPageController::class, 'edit'])->name('edit');
        Route::post('/', [PostController::class, 'store'])->middleware('throttle:240,1')->name('store');
        Route::get('{post}', [PostController::class, 'show'])->name('show');
        Route::put('{post}', [PostController::class, 'update'])->middleware('throttle:240,1')->name('update');
        Route::delete('{post}', [PostController::class, 'destroy'])->name('destroy');
        Route::post('{post}/validate', [PostController::class, 'validatePost'])->name('validate');
        Route::post('{post}/schedule', [PostController::class, 'schedule'])->name('schedule');
        Route::post('{post}/reschedule', [PostController::class, 'reschedule'])->name('reschedule');
        Route::post('{post}/publish', [PostController::class, 'publish'])->name('publish');
        Route::post('{post}/unschedule', [PostController::class, 'unschedule'])->name('unschedule');
        Route::post('{post}/duplicate', [PostController::class, 'duplicate'])->name('duplicate');
        Route::post('{post}/targets/{target}/retry', [PostController::class, 'retry'])->name('targets.retry');
        // "Try again" on a first comment, repost or delete later that failed after the post went out.
        Route::post('{post}/targets/{target}/after-publish/{run}/retry', [PostController::class, 'retryAfterPublish'])->middleware('throttle:30,1')->name('targets.after-publish.retry');
        // "Add to queue" and "Repeat": the two other ways of timing a post.
        Route::post('{post}/queue', [SeriesController::class, 'queue'])->name('queue');
        Route::post('{post}/repeat', [SeriesController::class, 'store'])->middleware('throttle:60,1')->name('repeat');
    });

// Repeating posts (series), as JSON: read, change from now on, stop.
Route::prefix('app/series')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->name('series.')
    ->group(function () {
        Route::get('{series}', [SeriesController::class, 'show'])->name('show');
        Route::patch('{series}', [SeriesController::class, 'update'])->middleware('throttle:60,1')->name('update');
        Route::delete('{series}', [SeriesController::class, 'destroy'])->name('stop');
    });

// Batch mode: many posts in one go. Two pages (Inertia) and the JSON the
// grid reads and writes. Who may do what is decided in App\Actions\Batch.
Route::prefix('app/batches')
    ->middleware(['auth', 'verified', EnsureTeamMembership::class])
    ->name('batches.')
    ->group(function () {
        Route::get('/', [BatchController::class, 'index'])->name('index');
        Route::get('template.csv', [BatchController::class, 'template'])->name('template');
        Route::get('new', [BatchPageController::class, 'create'])->name('create');
        Route::get('{batch}/edit', [BatchPageController::class, 'edit'])->name('edit');
        Route::post('/', [BatchController::class, 'store'])->middleware('throttle:30,1')->name('store');
        Route::get('{batch}', [BatchController::class, 'show'])->name('show');
        Route::patch('{batch}', [BatchController::class, 'update'])->middleware('throttle:120,1')->name('update');
        Route::delete('{batch}', [BatchController::class, 'destroy'])->name('destroy');
        Route::get('{batch}/rows', [BatchController::class, 'rows'])->name('rows');
        Route::post('{batch}/rows', [BatchController::class, 'addRows'])->middleware('throttle:120,1')->name('rows.store');
        Route::patch('{batch}/rows', [BatchController::class, 'updateRows'])->middleware('throttle:600,1')->name('rows.update');
        Route::delete('{batch}/rows', [BatchController::class, 'deleteRows'])->middleware('throttle:120,1')->name('rows.destroy');
        Route::post('{batch}/schedule', [BatchController::class, 'schedule'])->middleware('throttle:30,1')->name('schedule');
    });

// Where platforms send people back after sign-in. This exact path is what a
// superadmin registers in each developer console, so it has no workspace in it.
Route::middleware(['auth', 'verified', 'throttle:30,1'])->prefix('connect/{platform}')->group(function () {
    Route::get('/', [ConnectController::class, 'redirect'])->name('connect.redirect');
    Route::get('callback', [ConnectController::class, 'callback'])->name('connect.callback');
});

// ---------------------------------------------------------------------------
// Links made by the public API and MCP (begin). App\Api\Links\ConnectLinks and
// App\Api\UploadLinks\UploadLinks make them; docs/API.md E11, E15, E16.
// ---------------------------------------------------------------------------
// A connect link: signed and short-lived. It grants nothing: the person signs
// in as themselves and is then sent on to the normal start (`connect.redirect`).
Route::get('connect-links/{platform}', ConnectLinkController::class)
    ->middleware(['signed', 'auth', 'verified', 'throttle:30,1'])
    ->name('connect-links.open');

// A media upload link: no sign-in, the token in the address is the permission
// (sent back by the page in the X-Upload-Token header).
Route::prefix('u/{link}')->name('upload-links.')->middleware('throttle:240,1')->group(function () {
    Route::get('/', [UploadLinkController::class, 'show'])->middleware('throttle:60,1')->name('show');
    Route::post('files', [UploadLinkController::class, 'store'])->name('files.store');
    Route::get('files/{media}', [UploadLinkController::class, 'showFile'])->name('files.show');
    Route::post('files/{media}/complete', [UploadLinkController::class, 'complete'])->name('files.complete');
    Route::delete('files/{media}', [UploadLinkController::class, 'destroy'])->name('files.destroy');
    Route::post('done', [UploadLinkController::class, 'done'])->name('done');
});
// ---------------------------------------------------------------------------
// Links made by the public API and MCP (end).
// ---------------------------------------------------------------------------

Route::middleware(['auth'])->group(function () {
    // Fortify's "home" path: sends the user to Plan in their current workspace.
    Route::get('plan', function (Request $request) {
        $team = $request->user()->currentTeam ?? $request->user()->personalTeam();

        abort_if($team === null, 403);

        return to_route('plan');
    })->name('plan.current');

    // An invitation is addressed to an email address: only an account that has
    // verified that address may answer it. Without `verified`, anybody could
    // register with the invited address and join with the invitation's role.
    Route::middleware(['verified', 'throttle:20,1'])->group(function () {
        Route::post('invitations/{invitation}/accept', [TeamInvitationController::class, 'accept'])->name('invitations.accept');
        Route::delete('invitations/{invitation}', [TeamInvitationController::class, 'decline'])->name('invitations.decline');
    });
});

// ---------------------------------------------------------------------------
// Notifications (begin). The panel behind the bell as JSON, and the person's
// preferences in Settings. Always the signed-in person's own: no workspace
// in the address.
// ---------------------------------------------------------------------------
Route::middleware(['auth', 'verified'])->group(function () {
    Route::prefix('notifications')->name('notifications.')->middleware('throttle:120,1')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::post('read-all', [NotificationController::class, 'readAll'])->name('read-all');
        Route::post('{notification}/read', [NotificationController::class, 'read'])->name('read');
    });

    Route::get('settings/notifications', [NotificationPreferencesController::class, 'edit'])->name('notification-preferences.edit');
    Route::put('settings/notifications', [NotificationPreferencesController::class, 'update'])->middleware('throttle:30,1')->name('notification-preferences.update');
});
// ---------------------------------------------------------------------------
// Notifications (end).
// ---------------------------------------------------------------------------

require __DIR__.'/settings.php';

// The app's pages used to have the workspace in the path (/{workspace}/plan).
// Old bookmarks and links land on the same page under /app, in that workspace.
Route::get('{workspace}/{section}/{rest?}', function (Request $request, string $workspace, string $section, ?string $rest = null) {
    $query = http_build_query([...$request->query(), 'workspace' => $workspace]);

    return redirect('/app/'.$section.($rest === null ? '' : '/'.$rest).'?'.$query, 301);
})
    ->where('workspace', '(?!app(?:/|$))[a-z0-9][a-z0-9-]*')
    ->whereIn('section', ['plan', 'inbox', 'insights', 'flows', 'channels', 'posts', 'batches', 'media', 'series'])
    ->where('rest', '.*')
    ->middleware('throttle:60,1')
    ->name('legacy-workspace-path');
