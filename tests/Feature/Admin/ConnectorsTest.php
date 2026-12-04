<?php

namespace Tests\Feature\Admin;

use App\Actions\Admin\SaveConnectorApp;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Filament\Pages\Connectors;
use App\Models\Connector;
use App\Models\ConnectorApp;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

class ConnectorsTest extends AdminTestCase
{
    private const SECRET = 'fb-app-secret-0123456789abcdef';

    private function apps(): ConnectorApps
    {
        return app(ConnectorApps::class);
    }

    public function test_the_catalog_defines_the_fourteen_platforms(): void
    {
        $this->assertSame([
            'facebook', 'instagram', 'threads', 'tiktok', 'x', 'bluesky', 'mastodon',
            'telegram', 'pinterest', 'linkedin', 'youtube', 'google_business', 'tumblr', 'wordpress',
        ], app(ConnectorCatalog::class)->platforms());
    }

    public function test_the_page_lists_every_platform(): void
    {
        $this->actingAs($this->superadmin());

        $page = Livewire::test(Connectors::class);

        foreach (app(ConnectorCatalog::class)->all() as $definition) {
            $page->assertSee($definition->name);
        }
    }

    public function test_a_platform_starts_not_configured_and_disabled(): void
    {
        $this->assertSame(ConnectorApps::STATUS_NOT_CONFIGURED, $this->apps()->status('facebook'));
        $this->assertFalse($this->apps()->isEnabled('facebook'));
        $this->assertFalse($this->apps()->allows('facebook', 'publish'));
    }

    public function test_platforms_without_a_developer_app_only_need_switching_on(): void
    {
        $this->assertSame(ConnectorApps::STATUS_CONFIGURED, $this->apps()->status('bluesky'));
        $this->assertSame('https://bsky.social', $this->apps()->credential('bluesky', 'service_url'));
    }

    public function test_an_admin_can_configure_and_enable_a_connector(): void
    {
        $this->actingAs($admin = $this->superadmin());

        Livewire::test(Connectors::class)
            ->callAction(TestAction::make('configure')->table('facebook'), data: [
                'credentials' => [
                    'app_id' => '1234567890',
                    'app_secret' => self::SECRET,
                ],
                'enabled' => true,
                'inbox_enabled' => false,
                'review_status' => 'in_review',
            ])
            ->assertHasNoFormErrors();

        $this->apps()->flush();

        $this->assertSame(ConnectorApps::STATUS_ENABLED, $this->apps()->status('facebook'));
        $this->assertSame('1234567890', $this->apps()->credential('facebook', 'app_id'));
        $this->assertSame(self::SECRET, $this->apps()->credential('facebook', 'app_secret'));
        $this->assertTrue($this->apps()->allows('facebook', 'publish'));
        $this->assertFalse($this->apps()->allows('facebook', 'inbox'));

        $connector = Connector::query()->findOrFail('facebook');
        $this->assertSame('in_review', $connector->review_status->value);
        $this->assertSame($admin->id, $connector->updated_by);
    }

    public function test_credentials_are_stored_encrypted_with_a_hint(): void
    {
        app(SaveConnectorApp::class)->handle('facebook', ['app_id' => '1234567890', 'app_secret' => self::SECRET], []);

        $row = DB::table('connector_apps')->where('platform', 'facebook')->first();

        $this->assertNotNull($row);
        $this->assertStringNotContainsString(self::SECRET, (string) $row->credentials);
        $this->assertStringNotContainsString('1234567890', (string) $row->credentials);
        $this->assertSame(['app_secret' => 'cdef'], json_decode((string) $row->credentials_hint, true));
        $this->assertTrue((bool) $row->is_active);
    }

    public function test_a_connector_cannot_be_enabled_without_its_required_credentials(): void
    {
        $connector = app(SaveConnectorApp::class)->handle('telegram', ['bot_username' => 'zenister_bot'], ['enabled' => true]);

        $this->assertFalse($connector->enabled);
        $this->assertSame(ConnectorApps::STATUS_NOT_CONFIGURED, $this->apps()->status('telegram'));
    }

    public function test_a_saved_secret_is_never_sent_back_to_the_browser(): void
    {
        $this->actingAs($this->superadmin());
        app(SaveConnectorApp::class)->handle('facebook', ['app_id' => '1234567890', 'app_secret' => self::SECRET], []);

        $page = Livewire::test(Connectors::class)
            ->assertDontSee(self::SECRET)
            ->mountAction(TestAction::make('configure')->table('facebook'))
            ->assertMountedActionModalDontSee(self::SECRET)
            ->assertSchemaStateSet(['credentials.app_id' => '1234567890', 'credentials.app_secret' => null])
            ->assertMountedActionModalSee('cdef');

        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($page->snapshot));
        $this->assertStringNotContainsString(self::SECRET, $page->html());
    }

    public function test_the_form_shows_the_callback_url_and_scopes_to_copy(): void
    {
        $this->actingAs($this->superadmin());

        Livewire::test(Connectors::class)
            ->mountAction(TestAction::make('configure')->table('facebook'))
            ->assertMountedActionModalSee(url('/connect/facebook/callback'))
            ->assertMountedActionModalSee('pages_manage_posts');
    }

    public function test_leaving_a_secret_blank_keeps_the_saved_value(): void
    {
        $this->actingAs($this->superadmin());
        app(SaveConnectorApp::class)->handle('facebook', ['app_id' => '1234567890', 'app_secret' => self::SECRET], []);

        Livewire::test(Connectors::class)
            ->callAction(TestAction::make('configure')->table('facebook'), data: [
                'credentials' => ['app_id' => '999', 'app_secret' => ''],
            ])
            ->assertHasNoFormErrors();

        $this->apps()->flush();

        $this->assertSame('999', $this->apps()->credential('facebook', 'app_id'));
        $this->assertSame(self::SECRET, $this->apps()->credential('facebook', 'app_secret'));
        $this->assertSame(1, ConnectorApp::query()->where('platform', 'facebook')->count());
    }

    public function test_clearing_a_connector_removes_its_credentials_and_switches_it_off(): void
    {
        $this->actingAs($this->superadmin());
        app(SaveConnectorApp::class)->handle('facebook', ['app_id' => '1234567890', 'app_secret' => self::SECRET], ['enabled' => true]);

        Livewire::test(Connectors::class)
            ->callAction(TestAction::make('clear')->table('facebook'));

        $this->apps()->flush();

        $this->assertSame(ConnectorApps::STATUS_NOT_CONFIGURED, $this->apps()->status('facebook'));
        $this->assertFalse(Connector::query()->findOrFail('facebook')->enabled);
        $this->assertNull(DB::table('connector_apps')->where('platform', 'facebook')->value('credentials'));
    }
}
