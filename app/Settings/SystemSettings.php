<?php

namespace App\Settings;

use App\Models\SystemSetting;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Admin-managed settings: integration keys and system switches, stored
 * encrypted in `system_settings` and edited from /admin.
 *
 * Reading a value:
 *
 *     config('services.google.client_id');                        // usual way
 *     app(SystemSettings::class)->get('auth.google.client_id');   // stored value only
 *
 * A value saved in /admin is written over its config key at boot (see
 * IntegrationCatalog for the map), so it wins over .env; with nothing saved,
 * config keeps its .env value.
 *
 * Other processes: every save puts a new version in the shared cache. Each
 * request and each queued job compares it with the version this process
 * applied (refreshIfStale(): one cache read) and applies the settings again
 * when they differ, so a long-lived worker never keeps old values.
 *
 * The cache only ever holds the encrypted rows. Values are decrypted in
 * memory, per request.
 */
class SystemSettings
{
    /** Cache: the encrypted rows, with the version they were read at. */
    public const CACHE_KEY = 'system_settings.rows';

    /** Cache: changes on every save. Never reused, so it is safe to lose. */
    public const VERSION_KEY = 'system_settings.version';

    /** @var array<string, array{value: string, hint: string|null, is_secret: bool}>|null */
    private ?array $rows = null;

    /** @var array<string, mixed> */
    private array $decrypted = [];

    /**
     * @var array<string, mixed> For each config key currently overridden:
     *                           the value it had before (from .env).
     */
    private array $original = [];

    /** The version read from the cache for the rows held in memory. Null: the cache could not be read. */
    private ?string $version = null;

    private bool $versionLoaded = false;

    /** The version config was last written from. Null: not applied yet. */
    private ?string $appliedVersion = null;

    /**
     * The settings could not be read (no table yet, database or cache down).
     * Remembered so the rest of this request or job does not try again and
     * wait for the same failure on every lookup.
     */
    private bool $unavailable = false;

    private (Encrypter&StringEncrypter)|null $encrypter = null;

    /** @var list<Closure(): void> */
    private array $afterApplying = [];

    public function __construct(
        private IntegrationCatalog $catalog,
        private Container $container,
        private Config $config,
    ) {}

    /**
     * Get a stored value, or `$default` when nothing is stored.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->has($key)) {
            return $default;
        }

        if (! array_key_exists($key, $this->decrypted)) {
            try {
                $this->decrypted[$key] = json_decode($this->encrypter()->decryptString($this->rows()[$key]['value']), true);
            } catch (Throwable $e) {
                // Encrypted with a key we no longer have: treat as not set.
                report($e);

                $this->decrypted[$key] = null;
            }
        }

        return $this->decrypted[$key] ?? $default;
    }

    /**
     * Determine if an admin has saved a value for the key.
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->rows());
    }

    /**
     * Last characters of a stored secret, for display. Never the secret itself.
     */
    public function hint(string $key): ?string
    {
        return $this->rows()[$key]['hint'] ?? null;
    }

    /**
     * Save one value. Null or an empty string removes the stored value, so
     * config falls back to .env.
     */
    public function set(string $key, mixed $value, ?User $by = null): void
    {
        $this->put([$key => $value], $by);
    }

    /**
     * Save several values at once.
     *
     * @param  array<string, mixed>  $values
     */
    public function put(array $values, ?User $by = null): void
    {
        DB::transaction(function () use ($values, $by) {
            foreach ($values as $key => $value) {
                if ($value === null || $value === '') {
                    SystemSetting::query()->whereKey($key)->delete();

                    continue;
                }

                // Unknown keys are treated as secrets: safe by default.
                $secret = $this->catalog->fieldFor($key)?->isSecret() ?? true;

                SystemSetting::query()->updateOrCreate(['key' => $key], [
                    'group' => str_contains($key, '.') ? substr($key, 0, (int) strrpos($key, '.')) : $key,
                    'value' => $this->encrypter()->encryptString((string) json_encode($value)),
                    'is_secret' => $secret,
                    'hint' => $secret && is_string($value) ? self::hintFor($value) : null,
                    'updated_by' => $by?->id,
                ]);
            }
        });

        $this->flush();
        $this->apply();
    }

    /**
     * Remove stored values; config falls back to .env.
     */
    public function forget(string ...$keys): void
    {
        $this->put(array_fill_keys($keys, null));
    }

    /**
     * Write every stored value over the config key it is mapped to.
     * Called at boot, after each save, and when another process saved.
     *
     * Without an APP_KEY nothing can be decrypted, so nothing is applied:
     * the app must still boot far enough to run `php artisan key:generate`.
     */
    public function apply(): void
    {
        if (! $this->hasAppKey()) {
            return;
        }

        // Read before the rows: rows newer than their version only cause one
        // extra refresh, a version newer than its rows would hide a change.
        $this->loadVersion();

        foreach ($this->catalog->all() as $integration) {
            foreach ($integration->fields as $field) {
                if ($field->config === null) {
                    continue;
                }

                [$override, $value] = $this->resolve($integration->key($field->name), $field);

                if ($override) {
                    if (! array_key_exists($field->config, $this->original)) {
                        $this->original[$field->config] = $this->config->get($field->config);
                    }

                    $this->config->set($field->config, $value);
                } elseif (array_key_exists($field->config, $this->original)) {
                    // An override was removed: put the .env value back. Config
                    // that was never overridden is left exactly as it is.
                    $this->config->set($field->config, $this->original[$field->config]);

                    unset($this->original[$field->config]);
                }
            }
        }

        $this->appliedVersion = $this->version;

        foreach ($this->afterApplying as $callback) {
            $callback();
        }
    }

    /**
     * Apply the settings again when another process has saved since this
     * one last applied them. Costs one cache read when nothing changed.
     * Returns whether config was written again.
     *
     * Called at the start of every request (ApplySystemSettings) and before
     * every queued job (SettingsServiceProvider).
     */
    public function refreshIfStale(): bool
    {
        if (! $this->hasAppKey()) {
            return false;
        }

        $current = $this->currentVersion();

        // After a failed read, each new request or job gets one more try.
        if (! $this->unavailable && $current !== null && $current === $this->appliedVersion) {
            return false;
        }

        $this->forgetLoaded();
        $this->version = $current;
        $this->versionLoaded = true;
        $this->apply();

        return true;
    }

    /**
     * Run a callback every time config has been written, to drop services
     * that were built from the old values.
     *
     * @param  Closure(): void  $callback
     */
    public function afterApplying(Closure $callback): void
    {
        $this->afterApplying[] = $callback;
    }

    /**
     * Drop the cached rows in this process and in the shared cache, and
     * tell every other process that the settings changed.
     */
    public function flush(): void
    {
        $this->forgetLoaded();

        try {
            // Version first: a process that reads in between gets the new
            // version with no rows cached for it, and goes to the database.
            Cache::forever(self::VERSION_KEY, self::newVersion());
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // No cache store yet (fresh install): nothing to forget.
        }
    }

    /**
     * Last 4 characters of a secret, or nothing when it is too short to
     * show any of it safely.
     */
    public static function hintFor(string $secret): ?string
    {
        return mb_strlen($secret) >= 12 ? mb_substr($secret, -4) : null;
    }

    /**
     * Whether a stored value overrides the field's config key, and with
     * what. No override means config keeps its .env value.
     *
     * @return array{0: bool, 1: mixed}
     */
    private function resolve(string $key, Field $field): array
    {
        if (! $this->has($key)) {
            return [false, null];
        }

        $value = $this->get($key);

        // A stored value is never null: this one could not be decrypted.
        if ($value === null) {
            return [false, null];
        }

        if ($field->configMap === null) {
            return [true, $value];
        }

        $mapKey = is_bool($value) ? (int) $value : $value;

        return (is_int($mapKey) || is_string($mapKey)) && array_key_exists($mapKey, $field->configMap)
            ? [true, $field->configMap[$mapKey]]
            : [false, null];
    }

    /**
     * @return array<string, array{value: string, hint: string|null, is_secret: bool}>
     */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        try {
            $version = $this->loadVersion();

            // No version means no cache: go straight to the database.
            $cached = $version === null ? null : Cache::get(self::CACHE_KEY);

            // Rows cached under another version were read before a save.
            if (is_array($cached) && ($cached['version'] ?? null) === $version && is_array($cached['rows'] ?? null)) {
                return $this->rows = $cached['rows'];
            }

            $rows = SystemSetting::query()
                ->get()
                ->mapWithKeys(fn (SystemSetting $setting): array => [$setting->key => [
                    'value' => $setting->value,
                    'hint' => $setting->hint,
                    'is_secret' => $setting->is_secret,
                ]])
                ->all();

            if ($version !== null) {
                Cache::forever(self::CACHE_KEY, ['version' => $version, 'rows' => $rows]);
            }

            return $this->rows = $rows;
        } catch (Throwable) {
            // Before the first migration there is no table (or no cache
            // table), and the database can be unreachable. Behave as if
            // nothing is stored, and do not ask again until the next
            // request or job (refreshIfStale()): every lookup would
            // otherwise wait for the same connection failure.
            $this->unavailable = true;

            return $this->rows = [];
        }
    }

    /**
     * The version in the shared cache, created when there is none. Null
     * when the cache cannot be reached.
     */
    private function currentVersion(): ?string
    {
        try {
            return Cache::rememberForever(self::VERSION_KEY, fn (): string => self::newVersion());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The version for the rows this process holds, read once per load.
     */
    private function loadVersion(): ?string
    {
        if (! $this->versionLoaded) {
            $this->version = $this->currentVersion();
            $this->versionLoaded = true;
        }

        return $this->version;
    }

    private static function newVersion(): string
    {
        return (string) Str::ulid();
    }

    private function forgetLoaded(): void
    {
        $this->rows = null;
        $this->decrypted = [];
        $this->version = null;
        $this->versionLoaded = false;
        $this->unavailable = false;
    }

    private function hasAppKey(): bool
    {
        return filled($this->config->get('app.key'));
    }

    /**
     * Resolved on first use, not in the constructor: building the encrypter
     * throws when there is no APP_KEY, and this class is created at boot.
     */
    private function encrypter(): Encrypter&StringEncrypter
    {
        return $this->encrypter ??= $this->container->make(Encrypter::class);
    }
}
