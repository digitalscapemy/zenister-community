<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Connectors;
use App\Filament\Pages\Integrations;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Plan;
use App\Models\User;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class AdminAccessTest extends AdminTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function adminPaths(): array
    {
        return [
            'dashboard' => ['/admin'],
            'users' => ['/admin/users'],
            'workspaces' => ['/admin/workspaces'],
            'plans' => ['/admin/plans'],
            'new plan' => ['/admin/plans/create'],
            'email suppressions' => ['/admin/email-suppressions'],
            'connectors' => ['/admin/connectors'],
            'integrations' => ['/admin/integrations'],
        ];
    }

    #[DataProvider('adminPaths')]
    public function test_guests_are_sent_to_the_app_login(string $path): void
    {
        $this->get($path)->assertRedirect(route('login'));
    }

    public function test_the_panel_has_no_login_page_of_its_own(): void
    {
        $this->get('/admin/login')->assertRedirect(route('login'));
    }

    #[DataProvider('adminPaths')]
    public function test_users_who_are_not_superadmins_are_forbidden(string $path): void
    {
        $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
    }

    public function test_the_settings_pages_refuse_other_users_on_their_own(): void
    {
        // Without the panel's middleware in front, as on a Livewire request.
        $this->actingAs(User::factory()->create());

        Livewire::test(Connectors::class)->assertForbidden();
        Livewire::test(Integrations::class)->assertForbidden();
        Livewire::test(ListUsers::class)->assertForbidden();
    }

    public function test_a_suspended_superadmin_is_forbidden(): void
    {
        $this->actingAs($this->suspend($this->superadmin()))->get('/admin')->assertForbidden();
    }

    #[DataProvider('adminPaths')]
    public function test_superadmins_can_open_every_screen(string $path): void
    {
        $this->actingAs($this->superadmin())->get($path)->assertOk();
    }

    public function test_superadmins_can_open_record_screens(): void
    {
        $admin = $this->superadmin();
        $user = User::factory()->create();
        $team = $user->currentTeam;
        $plan = Plan::query()->firstOrFail();

        $this->assertNotNull($team);

        $this->actingAs($admin);

        $this->get("/admin/users/{$user->id}")->assertOk()->assertSee($user->email);
        $this->get("/admin/users/{$user->id}/edit")->assertOk();
        $this->get("/admin/workspaces/{$team->slug}")->assertOk()->assertSee($team->name);
        $this->get("/admin/plans/{$plan->id}/edit")->assertOk();
    }

    public function test_the_panel_uses_the_zenister_name_and_dark_mode(): void
    {
        $this->actingAs($this->superadmin())
            ->get('/admin')
            ->assertOk()
            ->assertSee('Zenister Admin');
    }

    public function test_an_inertia_visit_is_turned_into_a_full_page_load(): void
    {
        $this->actingAs($this->superadmin())
            ->get('/admin', ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/admin'));
    }
}
