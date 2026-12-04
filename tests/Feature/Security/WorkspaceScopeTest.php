<?php

use App\Enums\TeamRole;
use App\Http\Middleware\EnsureTeamMembership;
use App\Models\Channel;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Team;
use App\Models\User;
use App\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;

/*
| The safety net under the hand-written `where('team_id', …)`: while a
| request is bound to a workspace, a query that forgets the workspace finds
| nothing of another one (App\Tenancy\WorkspaceScope).
*/

function scopedWorkspace(): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    return [$user, $team, Channel::factory()->create(['team_id' => $team->id])];
}

afterEach(fn () => CurrentWorkspace::clear());

it('hides the rows of other workspaces from a query that forgot the workspace', function () {
    [, $mine, $myChannel] = scopedWorkspace();
    [, , $theirChannel] = scopedWorkspace();

    expect(Channel::query()->count())->toBe(2);

    CurrentWorkspace::run($mine->id, function () use ($myChannel, $theirChannel) {
        expect(Channel::query()->pluck('id')->all())->toBe([$myChannel->id])
            ->and(Channel::query()->find($theirChannel->id))->toBeNull()
            ->and(Channel::query()->whereKey($theirChannel->id)->update(['name' => 'Taken over']))->toBe(0)
            ->and(Channel::query()->whereKey($theirChannel->id)->delete())->toBe(0);
    });

    expect(CurrentWorkspace::id())->toBeNull()
        ->and($theirChannel->fresh()->name)->not->toBe('Taken over');
});

it('refuses to create a row for another workspace', function () {
    [, $mine] = scopedWorkspace();
    [, $theirs] = scopedWorkspace();

    CurrentWorkspace::run($mine->id, fn () => Channel::factory()->create(['team_id' => $theirs->id]));
})->throws(LogicException::class);

it('binds a request under /app/ to its workspace and lets go afterwards', function () {
    [$user, $mine, $myChannel] = scopedWorkspace();
    scopedWorkspace();

    // A controller that forgot `where('team_id', …)`.
    Route::middleware(['web', 'auth', EnsureTeamMembership::class])
        ->get('app/_forgetful', fn () => ['ids' => Channel::query()->pluck('id')->all(), 'bound' => CurrentWorkspace::id()]);

    $this->actingAs($user)
        ->getJson("/app/_forgetful?workspace={$mine->slug}")
        ->assertOk()
        ->assertExactJson(['ids' => [$myChannel->id], 'bound' => $mine->id]);

    expect(CurrentWorkspace::id())->toBeNull();
});

it('lets a queued job see every workspace, also when it runs inside the request', function () {
    [, $mine] = scopedWorkspace();
    scopedWorkspace();

    CurrentWorkspace::run($mine->id, function () {
        // QUEUE_CONNECTION=sync: the job runs here and now.
        dispatch(fn () => Cache::put('channels-seen-by-job', Channel::query()->count()));

        expect(Channel::query()->count())->toBe(1);
    });

    expect(Cache::get('channels-seen-by-job'))->toBe(2);
});

it('covers every model that has a team_id', function () {
    // Models that are read across workspaces by design: membership and
    // invitations (a person's own, in any workspace), the audit log and
    // billing records (/admin and the billing engine).
    $exempt = [
        'AuditLog', 'BillingCheckout', 'BillingCustomer', 'CouponRedemption', 'Invoice',
        'Membership', 'Payment', 'Subscription', 'TeamInvitation',
    ];

    $unscoped = [];

    foreach (Finder::create()->files()->in(app_path('Models'))->depth(0)->name('*.php') as $file) {
        $class = 'App\\Models\\'.$file->getBasename('.php');

        if (! is_subclass_of($class, Model::class) || in_array(class_basename($class), $exempt, true)) {
            continue;
        }

        if (Schema::hasColumn((new $class)->getTable(), 'team_id')
            && ! in_array(BelongsToWorkspace::class, class_uses_recursive($class), true)) {
            $unscoped[] = class_basename($class);
        }
    }

    expect($unscoped)->toBe([]);
});
