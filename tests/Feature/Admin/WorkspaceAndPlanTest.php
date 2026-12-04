<?php

namespace Tests\Feature\Admin;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use App\Enums\EmailSuppressionReason;
use App\Filament\Resources\EmailSuppressions\Pages\ManageEmailSuppressions;
use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\PlanEntitlementsForm;
use App\Filament\Resources\Teams\Pages\ListTeams;
use App\Filament\Resources\Teams\Pages\ViewTeam;
use App\Models\EmailSuppression;
use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

class WorkspaceAndPlanTest extends AdminTestCase
{
    private function team(): Team
    {
        $team = User::factory()->create()->currentTeam;

        $this->assertNotNull($team);

        return $team;
    }

    public function test_an_admin_can_move_a_workspace_to_another_plan(): void
    {
        $this->actingAs($this->superadmin());
        $team = $this->team();
        $pro = Plan::factory()->create(['key' => 'pro', 'name' => 'Pro', 'is_default' => false]);

        Livewire::test(ListTeams::class)
            ->callAction(TestAction::make('changePlan')->table($team), data: ['plan_id' => $pro->id])
            ->assertHasNoFormErrors();

        $subscription = $team->subscription()->first();

        $this->assertNotNull($subscription);
        $this->assertSame($pro->id, $subscription->plan_id);
        $this->assertSame('manual', $subscription->gateway);
        $this->assertSame(1, $team->subscriptions()->live()->count());
    }

    public function test_an_admin_can_override_limits_for_one_workspace(): void
    {
        $this->actingAs($this->superadmin());
        $team = $this->team();

        Livewire::test(ViewTeam::class, ['record' => $team->getRouteKey()])
            ->callAction('overrideLimits', data: [
                'overrides' => [
                    ['key' => Limit::Channels->value, 'limit' => 25, 'expires_at' => '2030-01-31 00:00:00'],
                    ['key' => Limit::PostsMonthly->value, 'limit' => null],
                    ['key' => Feature::Inbox->value, 'allowed' => true],
                ],
            ])
            ->assertHasNoFormErrors();

        $overrides = $team->refresh()->limit_overrides;

        $this->assertNotNull($overrides);
        $this->assertSame(25, $overrides[Limit::Channels->value]['value']);
        $this->assertArrayHasKey('expires_at', $overrides[Limit::Channels->value]);
        $this->assertNull($overrides[Limit::PostsMonthly->value]['value']);
        $this->assertArrayNotHasKey('expires_at', $overrides[Limit::PostsMonthly->value]);
        $this->assertTrue($overrides[Feature::Inbox->value]['value']);

        $entitlements = app(Entitlements::class)->for($team);

        $this->assertSame(25, $entitlements->limit(Limit::Channels));
        $this->assertNull($entitlements->limit(Limit::PostsMonthly));
        $this->assertTrue($entitlements->allows(Feature::Inbox));
    }

    public function test_removing_every_override_goes_back_to_the_plan(): void
    {
        $this->actingAs($this->superadmin());
        $team = $this->team();
        $team->forceFill(['limit_overrides' => [Limit::Channels->value => ['value' => 99]]])->save();

        Livewire::test(ViewTeam::class, ['record' => $team->getRouteKey()])
            ->callAction('overrideLimits', data: ['overrides' => []]);

        $this->assertNull($team->refresh()->limit_overrides);
    }

    public function test_the_workspace_page_shows_members_and_plan(): void
    {
        $this->actingAs($this->superadmin());
        $owner = User::factory()->create();
        $team = $owner->currentTeam;

        $this->assertNotNull($team);

        Livewire::test(ViewTeam::class, ['record' => $team->getRouteKey()])
            ->assertSee($owner->email)
            ->assertSee($owner->teamRole($team)?->label() ?? '')
            ->assertSee(Plan::default()->name ?? '');
    }

    public function test_an_admin_can_create_a_plan_with_limits_and_features(): void
    {
        $this->actingAs($this->superadmin());

        Livewire::test(CreatePlan::class)
            ->fillForm([
                'name' => 'Pro',
                'key' => 'pro',
                'status' => 'active',
                'trial_days' => 14,
                'tier' => 1,
                'sort' => 1,
                'is_public' => true,
                PlanEntitlementsForm::field(Limit::Channels->value) => 10,
                PlanEntitlementsForm::field(Limit::Members->value) => 5,
                PlanEntitlementsForm::field(Limit::PostsMonthly->value) => null,
                PlanEntitlementsForm::field(Feature::Inbox->value) => true,
                'connectors_all' => false,
                'connectors_list' => ['facebook', 'instagram'],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $plan = Plan::query()->where('key', 'pro')->firstOrFail();

        $this->assertSame(14, $plan->trial_days);
        $this->assertTrue($plan->is_public);
        $this->assertFalse($plan->is_default);
        $this->assertSame(10, $plan->entitlements[Limit::Channels->value]);
        $this->assertSame(5, $plan->entitlements[Limit::Members->value]);
        $this->assertNull($plan->entitlements[Limit::PostsMonthly->value]);
        $this->assertSame(0, $plan->entitlements[Limit::ActiveFlows->value]);
        $this->assertTrue($plan->entitlements[Feature::Inbox->value]);
        $this->assertFalse($plan->entitlements[Feature::Api->value]);
        $this->assertSame(['facebook', 'instagram'], $plan->entitlements[TeamEntitlements::CONNECTORS]);
    }

    public function test_editing_a_plan_shows_and_saves_its_entitlements(): void
    {
        $this->actingAs($this->superadmin());
        $plan = Plan::query()->where('key', 'free')->firstOrFail();
        $plan->update(['entitlements' => [...$plan->entitlements, 'future.key' => 'kept']]);

        Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()])
            ->assertSchemaStateSet([
                PlanEntitlementsForm::field(Limit::Channels->value) => $plan->entitlements[Limit::Channels->value],
                'connectors_all' => true,
            ])
            ->fillForm([
                PlanEntitlementsForm::field(Limit::Channels->value) => 7,
                PlanEntitlementsForm::field(Feature::Insights->value) => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $plan->refresh();

        $this->assertSame(7, $plan->entitlements[Limit::Channels->value]);
        $this->assertTrue($plan->entitlements[Feature::Insights->value]);
        $this->assertSame('*', $plan->entitlements[TeamEntitlements::CONNECTORS]);
        $this->assertSame('kept', $plan->entitlements['future.key']);
        $this->assertSame('free', $plan->key);
        $this->assertTrue($plan->is_default);
    }

    public function test_making_a_plan_the_default_moves_the_flag(): void
    {
        $this->actingAs($this->superadmin());
        $free = Plan::query()->where('key', 'free')->firstOrFail();
        $pro = Plan::factory()->create(['key' => 'pro', 'name' => 'Pro', 'is_default' => false]);

        Livewire::test(EditPlan::class, ['record' => $pro->getRouteKey()])
            ->fillForm(['is_default' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($pro->refresh()->is_default);
        $this->assertFalse($free->refresh()->is_default);
    }

    public function test_a_plan_in_use_cannot_be_deleted(): void
    {
        $this->actingAs($this->superadmin());
        $this->team();
        $free = Plan::query()->where('key', 'free')->firstOrFail();
        $unused = Plan::factory()->create(['key' => 'unused', 'is_default' => false]);

        Livewire::test(EditPlan::class, ['record' => $free->getRouteKey()])->assertActionHidden('delete');

        Livewire::test(EditPlan::class, ['record' => $unused->getRouteKey()])->callAction('delete');

        $this->assertNull(Plan::query()->find($unused->id));
    }

    public function test_an_admin_can_add_and_remove_a_suppressed_address(): void
    {
        $this->actingAs($this->superadmin());

        Livewire::test(ManageEmailSuppressions::class)
            ->callAction('create', data: ['email' => 'Blocked@Example.com'])
            ->assertHasNoFormErrors();

        $suppression = EmailSuppression::query()->where('email', 'blocked@example.com')->firstOrFail();

        $this->assertSame(EmailSuppressionReason::Manual, $suppression->reason);
        $this->assertSame(EmailSuppression::SOURCE_ADMIN, $suppression->source);

        Livewire::test(ManageEmailSuppressions::class)
            ->searchTable('blocked@')
            ->assertCanSeeTableRecords([$suppression])
            ->callAction(TestAction::make('delete')->table($suppression));

        $this->assertSame(0, EmailSuppression::query()->count());
    }
}
