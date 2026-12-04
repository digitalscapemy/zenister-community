<?php

use App\Models\SystemSetting;
use App\Providers\SettingsServiceProvider;
use App\Settings\IntegrationCatalog;
use App\Settings\SystemSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * A queued job that notes the config value it ran with.
 */
class ReadsPosthogHostJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** @var list<mixed> */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = config('services.posthog.host');
    }
}

/**
 * Settings as another process holds them: its own copy of config, the same
 * database and the same cache. What it saves does not touch this process's
 * config, exactly like an admin saving in a web request while a queue
 * worker keeps running.
 */
function anotherProcess(): SystemSettings
{
    return new SystemSettings(app(IntegrationCatalog::class), app(), new Repository(config()->all()));
}

/**
 * This process's settings, as they are once it has booted against a
 * migrated database (the test app boots before the tables exist).
 */
function bootedSettings(): SystemSettings
{
    $settings = app(SystemSettings::class);
    $settings->refreshIfStale();

    return $settings;
}

beforeEach(function () {
    ReadsPosthogHostJob::$seen = [];
});

it('puts a new version in the cache on every save', function () {
    $settings = bootedSettings();
    $first = Cache::get(SystemSettings::VERSION_KEY);

    $settings->set('analytics.posthog.host', 'https://eu.posthog.example');
    $second = Cache::get(SystemSettings::VERSION_KEY);

    $settings->forget('analytics.posthog.host');
    $third = Cache::get(SystemSettings::VERSION_KEY);

    expect($first)->toBeString()->not->toBeEmpty()
        ->and($second)->not->toBe($first)
        ->and($third)->not->toBe($second)->not->toBe($first);
});

it('does nothing while the version is unchanged, at the cost of one cache read', function () {
    $settings = bootedSettings();
    $settings->set('analytics.posthog.host', 'https://eu.posthog.example');

    DB::enableQueryLog();

    expect($settings->refreshIfStale())->toBeFalse()
        ->and($settings->refreshIfStale())->toBeFalse()
        ->and(DB::getQueryLog())->toBe([]);
});

it('applies settings saved by another process the next time it checks', function () {
    $worker = bootedSettings();
    $before = config('services.posthog.host');

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');

    // This process still runs on what it booted with.
    expect(config('services.posthog.host'))->toBe($before)->not->toBe('https://eu.posthog.example');

    expect($worker->refreshIfStale())->toBeTrue()
        ->and(config('services.posthog.host'))->toBe('https://eu.posthog.example')
        ->and($worker->get('analytics.posthog.host'))->toBe('https://eu.posthog.example')
        ->and($worker->refreshIfStale())->toBeFalse();
});

it('puts the .env value back when another process clears a setting', function () {
    $worker = bootedSettings();
    $fromEnv = config('services.posthog.host');

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');
    $worker->refreshIfStale();

    anotherProcess()->forget('analytics.posthog.host');

    expect($worker->refreshIfStale())->toBeTrue()
        ->and(config('services.posthog.host'))->toBe($fromEnv);
});

it('leaves config it never overrode alone when it applies again', function () {
    $worker = bootedSettings();

    config(['services.sendscape.webhook_secret' => 'set-at-runtime']);

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');
    $worker->refreshIfStale();

    expect(config('services.sendscape.webhook_secret'))->toBe('set-at-runtime');
});

it('gives a queued job the settings saved after the worker booted', function () {
    bootedSettings();

    ReadsPosthogHostJob::dispatch();

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');

    ReadsPosthogHostJob::dispatch();

    anotherProcess()->set('analytics.posthog.host', 'https://us.posthog.example');

    ReadsPosthogHostJob::dispatch();

    [$first, $second, $third] = ReadsPosthogHostJob::$seen;

    expect($first)->not->toBe('https://eu.posthog.example')
        ->and($second)->toBe('https://eu.posthog.example')
        ->and($third)->toBe('https://us.posthog.example');
});

it('also checks while the worker is idle, on each pass of its loop', function () {
    bootedSettings();

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');

    event(new Looping('database', 'default'));

    expect(config('services.posthog.host'))->toBe('https://eu.posthog.example');
});

it('never pauses the worker: the loop listener answers nothing, stale or not', function () {
    bootedSettings();

    // The worker asks its Looping listeners and stops taking jobs on `false`.
    expect(app('events')->until(new Looping('database', 'default')))->toBeNull();

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');

    expect(app('events')->until(new Looping('database', 'default')))->toBeNull()
        ->and(config('services.posthog.host'))->toBe('https://eu.posthog.example');
});

it('runs every job on a real worker, whether or not settings changed in between', function () {
    config(['queue.default' => 'database']);
    bootedSettings();

    ReadsPosthogHostJob::dispatch();
    ReadsPosthogHostJob::dispatch();

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');

    ReadsPosthogHostJob::dispatch();
    ReadsPosthogHostJob::dispatch();

    // One worker process working through the queue, as `queue:work` does.
    // The memory allowance is the test suite's, not a worker's: this
    // "worker" is the PHPUnit process, which holds every test before it.
    $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 2048])->assertSuccessful();

    expect(ReadsPosthogHostJob::$seen)->toHaveCount(4)
        ->and(ReadsPosthogHostJob::$seen[3])->toBe('https://eu.posthog.example')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('applies them at the start of a web request too', function () {
    bootedSettings();

    anotherProcess()->set('analytics.posthog.host', 'https://eu.posthog.example');

    $this->get('/up')->assertOk();

    expect(config('services.posthog.host'))->toBe('https://eu.posthog.example');
});

it('drops mailers that were built from the old settings', function () {
    $worker = bootedSettings();
    $worker->put(['mail.sendscape.api_key' => 'ss_live_key_old_0123456789']);

    $old = Mail::mailer('sendscape');

    expect(Mail::mailer('sendscape'))->toBe($old);

    anotherProcess()->put(['mail.sendscape.api_key' => 'ss_live_key_new_9876543210']);
    $worker->refreshIfStale();

    expect(config('services.sendscape.key'))->toBe('ss_live_key_new_9876543210')
        ->and(Mail::mailer('sendscape'))->not->toBe($old);
});

it('ignores rows that a slow reader cached after a newer save', function () {
    $worker = bootedSettings();
    $worker->set('analytics.posthog.host', 'https://eu.posthog.example');

    // A reader that started before the save writes what it read back late.
    Cache::forever(SystemSettings::CACHE_KEY, ['version' => 'an-older-version', 'rows' => []]);

    $fresh = anotherProcess();

    expect($fresh->get('analytics.posthog.host'))->toBe('https://eu.posthog.example')
        ->and(Cache::get(SystemSettings::CACHE_KEY)['version'])->toBe(Cache::get(SystemSettings::VERSION_KEY));
});

it('recovers when the version is lost from the cache', function () {
    $worker = bootedSettings();
    $worker->set('analytics.posthog.host', 'https://eu.posthog.example');
    $version = Cache::get(SystemSettings::VERSION_KEY);

    Cache::forget(SystemSettings::VERSION_KEY);

    expect($worker->refreshIfStale())->toBeTrue()
        ->and(config('services.posthog.host'))->toBe('https://eu.posthog.example')
        ->and(Cache::get(SystemSettings::VERSION_KEY))->toBeString()->not->toBe($version);
});

it('still keeps only encrypted values in the cache', function () {
    $worker = bootedSettings();
    $worker->set('auth.google.client_secret', 'GOCSPX-super-secret-value-9f3a');
    $worker->get('auth.google.client_secret');

    $cached = Cache::get(SystemSettings::CACHE_KEY);

    expect($cached['rows'])->toHaveKey('auth.google.client_secret')
        ->and(serialize($cached))->not->toContain('GOCSPX-super-secret-value-9f3a');
});

// ── Boot robustness ──────────────────────────────────────────────────────────

it('boots without an APP_KEY and applies nothing', function () {
    bootedSettings()->set('analytics.posthog.host', 'https://eu.posthog.example');
    $version = Cache::get(SystemSettings::VERSION_KEY);

    config(['app.key' => null, 'services.posthog.host' => 'from-env']);
    app()->forgetInstance(SystemSettings::class);
    app()->forgetInstance('encrypter');

    // What `php artisan key:generate` goes through before it can run.
    (new SettingsServiceProvider(app()))->boot();

    $settings = app(SystemSettings::class);

    expect(config('services.posthog.host'))->toBe('from-env')
        ->and($settings->refreshIfStale())->toBeFalse()
        ->and(config('services.posthog.host'))->toBe('from-env')
        ->and(Cache::get(SystemSettings::VERSION_KEY))->toBe($version);
});

it('asks an unreachable database once per request, not once per lookup', function () {
    bootedSettings()->set('analytics.posthog.host', 'https://eu.posthog.example');

    $default = DB::getDefaultConnection();
    $attempts = 0;

    config(['database.connections.unreachable' => [
        'driver' => 'sqlite',
        'database' => '/nonexistent/zenister.sqlite',
        'prefix' => '',
    ]]);

    DB::connection('unreachable')->beforeExecuting(function () use (&$attempts) {
        $attempts++;
    });

    // Rows are in nobody's cache, so every read has to go to the database.
    Cache::forget(SystemSettings::CACHE_KEY);
    config(['services.posthog.host' => 'from-env']);

    $settings = anotherProcess();

    try {
        DB::setDefaultConnection('unreachable');

        // Boot: one lookup per catalog field, around thirty of them.
        $settings->apply();

        foreach (range(1, 25) as $ignored) {
            $settings->has('auth.google.client_id');
            $settings->get('mail.sendscape.api_key');
            $settings->hint('billing.stripe.secret_key');
        }

        expect($attempts)->toBe(1)
            ->and($settings->has('analytics.posthog.host'))->toBeFalse();

        // The next request or job gets one more try, and no more.
        $settings->refreshIfStale();
        $settings->has('auth.google.client_id');

        expect($attempts)->toBe(2);
    } finally {
        DB::setDefaultConnection($default);
    }

    // The database is back: the next check finds the settings again.
    expect($settings->refreshIfStale())->toBeTrue()
        ->and($settings->get('analytics.posthog.host'))->toBe('https://eu.posthog.example')
        ->and(SystemSetting::query()->count())->toBe(1);
});
