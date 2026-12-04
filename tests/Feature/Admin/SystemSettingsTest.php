<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\Integrations;
use App\Models\SystemSetting;
use App\Providers\SettingsServiceProvider;
use App\Settings\IntegrationCatalog;
use App\Settings\SystemSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class SystemSettingsTest extends AdminTestCase
{
    private const SECRET = 'GOCSPX-super-secret-value-9f3a';

    private function settings(): SystemSettings
    {
        return app(SystemSettings::class);
    }

    public function test_values_are_stored_encrypted(): void
    {
        $this->settings()->set('auth.google.client_secret', self::SECRET);

        $row = DB::table('system_settings')->where('key', 'auth.google.client_secret')->first();

        $this->assertNotNull($row);
        $this->assertSame('auth.google', $row->group);
        $this->assertStringNotContainsString(self::SECRET, (string) $row->value);
        $this->assertSame(self::SECRET, json_decode(Crypt::decryptString((string) $row->value), true));
        $this->assertTrue((bool) $row->is_secret);
        $this->assertSame('9f3a', $row->hint);
    }

    public function test_values_that_are_not_secret_have_no_hint_and_are_still_encrypted(): void
    {
        $this->settings()->set('auth.google.client_id', 'client-id-1234567890.apps.googleusercontent.com');

        $row = DB::table('system_settings')->where('key', 'auth.google.client_id')->first();

        $this->assertNotNull($row);
        $this->assertFalse((bool) $row->is_secret);
        $this->assertNull($row->hint);
        $this->assertStringNotContainsString('client-id-1234567890', (string) $row->value);
    }

    public function test_a_saved_value_overrides_config_and_clearing_it_restores_the_env_value(): void
    {
        // Boot again with a value in config, as if .env had set it.
        config(['services.google.client_id' => 'from-env']);
        $this->app->forgetInstance(SystemSettings::class);
        $settings = $this->app->make(SystemSettings::class);
        $settings->apply();

        $this->assertSame('from-env', config('services.google.client_id'));

        $settings->set('auth.google.client_id', 'from-admin');

        $this->assertSame('from-admin', config('services.google.client_id'));
        $this->assertSame('from-admin', $settings->get('auth.google.client_id'));

        $settings->forget('auth.google.client_id');

        $this->assertSame('from-env', config('services.google.client_id'));
        $this->assertNull($settings->get('auth.google.client_id'));
    }

    public function test_saved_values_are_applied_when_the_app_boots(): void
    {
        $this->settings()->put([
            'mail.sendscape.api_key' => 'ss_live_key_0123456789',
            'mail.sendscape.from_address' => 'hello@zenister.test',
            'mail.sendscape.enabled' => true,
        ]);

        // A new request: config as .env gives it, and fresh service instances.
        config([
            'services.sendscape.key' => null,
            'mail.from.address' => 'hello@example.com',
            'mail.default' => 'array',
        ]);
        $this->app->forgetInstance(SystemSettings::class);

        (new SettingsServiceProvider($this->app))->boot();

        $this->assertSame('ss_live_key_0123456789', config('services.sendscape.key'));
        $this->assertSame('hello@zenister.test', config('mail.from.address'));
        $this->assertSame('sendscape', config('mail.default'));
    }

    public function test_a_test_email_goes_through_sendscape_even_when_it_is_not_the_default_mailer(): void
    {
        config(['services.sendscape.key' => 'ss_test_key', 'mail.default' => 'array', 'mail.from.address' => 'hello@zenister.test']);

        $this->actingAs($this->superadmin());

        Http::fake(['api.sendscape.ai/*' => Http::response(['id' => 'em_123', 'message_id' => '<m@sendscape>'])]);

        Livewire::test(Integrations::class)
            ->callAction(TestAction::make('sendTestEmail')->table('mail-sendscape'), data: ['to' => 'owner@zenister.test'])
            ->assertNotified('Test email sent to owner@zenister.test');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.sendscape.ai/v1/emails'
            && $request['to'] === ['owner@zenister.test']
            && $request['subject'] === 'Zenister test email'
            && $request->hasHeader('Authorization', 'Bearer ss_test_key'));
    }

    public function test_a_failed_test_email_shows_what_sendscape_said(): void
    {
        config(['services.sendscape.key' => 'ss_test_key', 'mail.from.address' => 'hello@unverified.test']);

        $this->actingAs($this->superadmin());

        Http::fake(['api.sendscape.ai/*' => Http::response(['error' => 'domain_not_verified', 'message' => 'The from domain is not verified.'], 422)]);

        Livewire::test(Integrations::class)
            ->callAction(TestAction::make('sendTestEmail')->table('mail-sendscape'), data: ['to' => 'owner@zenister.test'])
            ->assertNotified('Sendscape did not send the email');
    }

    public function test_turning_a_mapped_switch_off_leaves_the_env_value_in_place(): void
    {
        $default = config('mail.default');

        $this->settings()->set('mail.sendscape.enabled', false);

        $this->assertSame($default, config('mail.default'));
    }

    public function test_the_cache_holds_only_encrypted_values_and_is_busted_on_save(): void
    {
        $settings = $this->settings();
        $settings->set('auth.github.client_secret', self::SECRET);

        $this->assertSame(self::SECRET, $settings->get('auth.github.client_secret'));
        $this->assertStringNotContainsString(self::SECRET, serialize(Cache::get(SystemSettings::CACHE_KEY)));

        $settings->set('auth.github.client_secret', 'a-different-secret-value-77zz');

        $this->assertSame('a-different-secret-value-77zz', $settings->get('auth.github.client_secret'));
        $this->assertSame('77zz', $settings->hint('auth.github.client_secret'));
    }

    public function test_short_secrets_get_no_hint(): void
    {
        $this->assertNull(SystemSettings::hintFor('short'));
        $this->assertSame('cdef', SystemSettings::hintFor('0123456789abcdef'));
    }

    public function test_every_catalog_field_that_maps_to_config_points_at_an_existing_key(): void
    {
        foreach (app(IntegrationCatalog::class)->all() as $integration) {
            foreach ($integration->fields as $field) {
                if ($field->config === null) {
                    continue;
                }

                $this->assertTrue(
                    config()->has($field->config),
                    "{$integration->group}.{$field->name} maps to missing config key [{$field->config}].",
                );
            }
        }
    }

    public function test_an_admin_can_save_an_integration_from_the_page(): void
    {
        $this->actingAs($admin = $this->superadmin());

        Livewire::test(Integrations::class)
            ->callAction(TestAction::make('configure')->table('auth-google'), data: [
                'client_id' => 'google-client-id',
                'client_secret' => self::SECRET,
                'enabled' => true,
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('google-client-id', config('services.google.client_id'));
        $this->assertSame(self::SECRET, config('services.google.client_secret'));
        $this->assertTrue(config('services.google.enabled'));
        $this->assertSame($admin->id, SystemSetting::query()->findOrFail('auth.google.client_secret')->updated_by);
    }

    public function test_a_saved_secret_is_never_sent_back_to_the_browser(): void
    {
        $this->actingAs($this->superadmin());
        $this->settings()->put([
            'auth.google.client_id' => 'google-client-id',
            'auth.google.client_secret' => self::SECRET,
        ]);

        $page = Livewire::test(Integrations::class)
            ->assertDontSee(self::SECRET)
            ->mountAction(TestAction::make('configure')->table('auth-google'))
            ->assertMountedActionModalDontSee(self::SECRET)
            // The non-secret value is filled in; the secret only shows its last characters.
            ->assertSchemaStateSet(['client_id' => 'google-client-id', 'client_secret' => null])
            ->assertMountedActionModalSee('9f3a');

        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($page->snapshot));
        $this->assertStringNotContainsString(self::SECRET, $page->html());
    }

    public function test_leaving_a_secret_blank_keeps_the_saved_value(): void
    {
        $this->actingAs($this->superadmin());
        $this->settings()->put([
            'auth.google.client_id' => 'old-id',
            'auth.google.client_secret' => self::SECRET,
        ]);

        Livewire::test(Integrations::class)
            ->callAction(TestAction::make('configure')->table('auth-google'), data: [
                'client_id' => 'new-id',
                'client_secret' => '',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame('new-id', $this->settings()->get('auth.google.client_id'));
        $this->assertSame(self::SECRET, $this->settings()->get('auth.google.client_secret'));
    }

    public function test_required_fields_are_validated(): void
    {
        $this->actingAs($this->superadmin());

        Livewire::test(Integrations::class)
            ->callAction(TestAction::make('configure')->table('auth-google'), data: [
                'client_id' => '',
                'client_secret' => '',
            ])
            ->assertHasFormErrors(['client_id', 'client_secret']);

        $this->assertSame(0, SystemSetting::query()->count());
    }

    public function test_clearing_an_integration_removes_everything_saved_for_it(): void
    {
        $this->actingAs($this->superadmin());
        $this->settings()->put([
            'auth.google.client_id' => 'google-client-id',
            'auth.google.client_secret' => self::SECRET,
            'auth.github.client_id' => 'github-client-id',
        ]);

        Livewire::test(Integrations::class)
            ->callAction(TestAction::make('clear')->table('auth-google'));

        $this->assertSame(['auth.github.client_id'], SystemSetting::query()->pluck('key')->all());
    }
}
