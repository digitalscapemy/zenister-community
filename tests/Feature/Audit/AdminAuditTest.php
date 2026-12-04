<?php

use App\Audit\AuditActor;
use App\Enums\EmailSuppressionReason;
use App\Filament\Pages\Connectors;
use App\Filament\Pages\Integrations;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\EmailSuppressions\Pages\ManageEmailSuppressions;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Teams\Pages\ListTeams;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AuditLog;
use App\Models\EmailSuppression;
use App\Models\Plan;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

const AUDIT_TEST_SECRET = 'GOCSPX-super-secret-value-9f3a';

/**
 * Every entry as one string, to prove a value is nowhere in the log.
 */
function auditLogDump(): string
{
    return (string) json_encode(AuditLog::query()->get()->map->getAttributes()->all());
}

beforeEach(function () {
    $this->admin = superadmin();
    $this->actingAs($this->admin);
});

it('records suspending and unsuspending a user', function () {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)->callAction(TestAction::make('suspend')->table($user), data: ['reason' => 'Spam']);

    $entry = auditEntry('admin.user.suspended');

    expect($entry)->not->toBeNull()
        ->and($entry->actor_type)->toBe(AuditActor::Admin)
        ->and($entry->actor_id)->toBe($this->admin->id)
        ->and($entry->subject_type)->toBe('user')
        ->and($entry->subject_id)->toBe((string) $user->id)
        ->and($entry->changes)->toBe(['reason' => 'Spam'])
        ->and($entry->summary)->toBe($user->email);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('unsuspend')->table($user));

    expect(auditEntry('admin.user.unsuspended')?->subject_id)->toBe((string) $user->id);
});

it('records granting and revoking superadmin access', function () {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)->callAction(TestAction::make('makeSuperadmin')->table($user));
    Livewire::test(ListUsers::class)->callAction(TestAction::make('removeSuperadmin')->table($user));

    expect(auditEntry('admin.user.superadmin_granted')?->subject_id)->toBe((string) $user->id)
        ->and(auditEntry('admin.user.superadmin_revoked')?->actor_id)->toBe($this->admin->id);
});

it('records the make-superadmin command as a system action', function () {
    auth()->logout();
    $user = User::factory()->create();

    $this->artisan('zenister:make-superadmin', ['email' => $user->email])->assertSuccessful();

    $entry = auditEntry('admin.user.superadmin_granted');

    expect($entry->actor_type)->toBe(AuditActor::System)
        ->and($entry->actor_id)->toBeNull()
        ->and($entry->subject_id)->toBe((string) $user->id)
        ->and($entry->changes)->toBe(['via' => 'zenister:make-superadmin']);

    $this->artisan('zenister:make-superadmin', ['email' => $user->email, '--revoke' => true])->assertSuccessful();

    expect(auditEntry('admin.user.superadmin_revoked')?->actor_type)->toBe(AuditActor::System);
});

it('records marking an email as verified and editing a user', function () {
    $user = User::factory()->unverified()->create(['name' => 'Old Name']);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('verifyEmail')->table($user));

    expect(auditEntry('admin.user.email_verified')?->subject_id)->toBe((string) $user->id);

    Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
        ->fillForm(['name' => 'New Name'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(auditEntry('admin.user.updated')?->changes)->toBe(['name' => ['from' => 'Old Name', 'to' => 'New Name']]);
});

it('records creating, updating and deleting a plan', function () {
    Livewire::test(CreatePlan::class)
        ->fillForm(['name' => 'Studio', 'key' => 'studio', 'status' => 'active', 'trial_days' => 0, 'tier' => 3, 'sort' => 5])
        ->call('create')
        ->assertHasNoFormErrors();

    $plan = Plan::query()->where('key', 'studio')->firstOrFail();
    $created = auditEntry('admin.plan.created');

    expect($created->subject_type)->toBe('plan')
        ->and($created->subject_id)->toBe($plan->id)
        ->and($created->changes['key'])->toBe('studio');

    Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])
        ->fillForm(['name' => 'Studio Plus', 'tier' => 4])
        ->call('save')
        ->assertHasNoFormErrors();

    $updated = auditEntry('admin.plan.updated');

    expect($updated->changes['fields_changed'])->toEqualCanonicalizing(['name', 'tier'])
        ->and($updated->changes['before'])->toMatchArray(['name' => 'Studio', 'tier' => 3])
        ->and($updated->changes['after'])->toMatchArray(['name' => 'Studio Plus', 'tier' => 4]);

    // Saving again without changing anything adds no entry.
    Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])->call('save');

    expect(AuditLog::query()->where('action', 'admin.plan.updated')->count())->toBe(1);

    Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])->callAction('delete');

    expect(Plan::query()->whereKey($plan->id)->exists())->toBeFalse()
        ->and(auditEntry('admin.plan.deleted')?->changes)->toBe(['key' => 'studio']);
});

it('records a workspace plan change and limit overrides against the workspace', function () {
    $team = User::factory()->create()->currentTeam;
    $pro = Plan::factory()->create(['key' => 'pro', 'name' => 'Pro']);

    Livewire::test(ListTeams::class)
        ->callAction(TestAction::make('changePlan')->table($team), data: ['plan_id' => $pro->id]);

    $changed = auditEntry('admin.workspace.plan_changed');

    expect($changed->team_id)->toBe($team->id)
        ->and($changed->subject_type)->toBe('workspace')
        ->and($changed->changes['to'])->toBe('pro')
        ->and($changed->changes['from'])->not->toBe('pro');

    Livewire::test(ViewTeam::class, ['record' => $team->getRouteKey()])
        ->callAction('overrideLimits', data: ['overrides' => [
            ['key' => 'channels.max', 'limit' => 25, 'allowed' => false, 'expires_at' => null],
        ]]);

    $overridden = auditEntry('admin.workspace.limits_overridden');

    expect($overridden->team_id)->toBe($team->id)
        ->and($overridden->changes['before'])->toBe([])
        ->and($overridden->changes['after'])->toBe(['channels.max' => ['value' => 25]]);
});

it('records which integration fields changed, never their values', function () {
    Livewire::test(Integrations::class)
        ->callAction(TestAction::make('configure')->table('auth-google'), data: [
            'client_id' => 'google-client-id',
            'client_secret' => AUDIT_TEST_SECRET,
            'enabled' => true,
        ])
        ->assertHasNoFormErrors();

    $saved = auditEntry('admin.integration.saved');

    expect($saved->subject_type)->toBe('integration')
        ->and($saved->subject_id)->toBe('auth.google')
        ->and($saved->changes['fields_changed'])->toEqualCanonicalizing(['client_id', 'client_secret', 'enabled'])
        ->and($saved->changes['enabled'])->toBeTrue()
        ->and(auditLogDump())->not->toContain(AUDIT_TEST_SECRET)
        ->and(auditLogDump())->not->toContain('google-client-id');

    // Saving the same values again changes nothing, so nothing is logged.
    Livewire::test(Integrations::class)
        ->callAction(TestAction::make('configure')->table('auth-google'), data: [
            'client_id' => 'google-client-id',
            'client_secret' => '',
            'enabled' => true,
        ]);

    expect(AuditLog::query()->where('action', 'admin.integration.saved')->count())->toBe(1);

    Livewire::test(Integrations::class)->callAction(TestAction::make('clear')->table('auth-google'));

    $cleared = auditEntry('admin.integration.cleared');

    expect($cleared->actor_id)->toBe($this->admin->id)
        ->and($cleared->changes['fields_cleared'])->toEqualCanonicalizing(['client_id', 'client_secret', 'enabled']);
});

it('records connector saves, switches and clears without the credentials', function () {
    Livewire::test(Connectors::class)
        ->callAction(TestAction::make('configure')->table('facebook'), data: [
            'credentials' => ['app_id' => '1234567890', 'app_secret' => AUDIT_TEST_SECRET],
            'enabled' => true,
        ])
        ->assertHasNoFormErrors();

    $saved = auditEntry('admin.connector.saved');

    expect($saved->subject_type)->toBe('connector')
        ->and($saved->subject_id)->toBe('facebook')
        ->and($saved->changes['credential_fields_set'])->toEqualCanonicalizing(['app_id', 'app_secret'])
        ->and($saved->changes['enabled'])->toBeTrue()
        ->and(auditEntry('admin.connector.enabled')?->subject_id)->toBe('facebook')
        ->and(auditLogDump())->not->toContain(AUDIT_TEST_SECRET)
        ->and(auditLogDump())->not->toContain('1234567890');

    Livewire::test(Connectors::class)
        ->callAction(TestAction::make('configure')->table('facebook'), data: ['enabled' => false]);

    expect(auditEntry('admin.connector.disabled')?->subject_id)->toBe('facebook');

    Livewire::test(Connectors::class)->callAction(TestAction::make('clear')->table('facebook'));

    expect(auditEntry('admin.connector.cleared')?->actor_id)->toBe($this->admin->id);
});

it('records adding and removing a suppressed address', function () {
    Livewire::test(ManageEmailSuppressions::class)
        ->callAction('create', data: ['email' => 'Blocked@Example.com'])
        ->assertHasNoFormErrors();

    $suppression = EmailSuppression::query()->sole();

    expect(auditEntry('admin.email_suppression.added')?->changes)->toMatchArray(['email' => 'blocked@example.com', 'reason' => 'manual']);

    Livewire::test(ManageEmailSuppressions::class)->callAction(TestAction::make('delete')->table($suppression));

    expect(EmailSuppression::query()->count())->toBe(0)
        ->and(auditEntry('admin.email_suppression.removed')?->summary)->toBe('blocked@example.com');
});

it('records each address removed in bulk', function () {
    $first = EmailSuppression::suppress('one@example.com', EmailSuppressionReason::Manual, EmailSuppression::SOURCE_ADMIN);
    $second = EmailSuppression::suppress('two@example.com', EmailSuppressionReason::Manual, EmailSuppression::SOURCE_ADMIN);

    Livewire::test(ManageEmailSuppressions::class)
        ->selectTableRecords([$first->id, $second->id])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect(EmailSuppression::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'admin.email_suppression.removed')->pluck('summary')->all())
        ->toEqualCanonicalizing(['one@example.com', 'two@example.com']);
});

it('lists entries on a read-only page that can be filtered', function () {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)->callAction(TestAction::make('suspend')->table($user), data: ['reason' => 'Spam']);
    Livewire::test(ListUsers::class)->callAction(TestAction::make('unsuspend')->table($user));

    $suspended = auditEntry('admin.user.suspended');
    $unsuspended = auditEntry('admin.user.unsuspended');

    $this->get('/admin/audit-log')->assertOk()->assertSee('admin.user.suspended');

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$suspended, $unsuspended])
        ->assertActionDoesNotExist('create')
        ->assertActionDoesNotExist(TestAction::make('edit')->table($suspended))
        ->assertActionDoesNotExist(TestAction::make('delete')->table($suspended))
        ->filterTable('action', 'admin.user.suspended')
        ->assertCanSeeTableRecords([$suspended])
        ->assertCanNotSeeTableRecords([$unsuspended])
        ->resetTableFilters()
        ->filterTable('actor_id', $this->admin->id)
        ->assertCanSeeTableRecords([$suspended, $unsuspended])
        ->resetTableFilters()
        ->filterTable('actor_type', 'system')
        ->assertCanNotSeeTableRecords([$suspended, $unsuspended])
        ->resetTableFilters()
        ->filterTable('created_at', ['from' => now()->addDay()->toDateString()])
        ->assertCanNotSeeTableRecords([$suspended, $unsuspended])
        ->resetTableFilters()
        ->filterTable('created_at', ['from' => now()->subDay()->toDateString(), 'until' => now()->toDateString()])
        ->assertCanSeeTableRecords([$suspended, $unsuspended]);
});

it('filters the page by workspace', function () {
    $member = User::factory()->create();
    $team = $member->currentTeam;
    $pro = Plan::factory()->create(['key' => 'pro', 'name' => 'Pro']);

    Livewire::test(ListTeams::class)
        ->callAction(TestAction::make('changePlan')->table($team), data: ['plan_id' => $pro->id]);
    Livewire::test(ListUsers::class)->callAction(TestAction::make('suspend')->table($member), data: ['reason' => null]);

    Livewire::test(ListAuditLogs::class)
        ->filterTable('team_id', $team->id)
        ->assertCanSeeTableRecords([auditEntry('admin.workspace.plan_changed')])
        ->assertCanNotSeeTableRecords([auditEntry('admin.user.suspended')]);
});

it('shows the full entry in a view modal', function () {
    $user = User::factory()->create();

    Livewire::test(ListUsers::class)->callAction(TestAction::make('suspend')->table($user), data: ['reason' => 'Spam']);

    Livewire::test(ListAuditLogs::class)
        ->mountAction(TestAction::make('view')->table(auditEntry('admin.user.suspended')))
        ->assertMountedActionModalSee(['admin.user.suspended', $this->admin->email, 'Spam']);
});

it('is closed to everyone who is not a superadmin', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/admin/audit-log')->assertForbidden();

    Livewire::test(ListAuditLogs::class)->assertForbidden();
});
