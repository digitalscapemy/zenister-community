<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Connectors\ConnectorApps;
use App\Connectors\ConnectorCatalog;
use App\Models\Connector;
use App\Models\ConnectorApp;
use App\Models\User;
use App\Settings\SystemSettings;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Save a platform's developer app credentials and its switches from /admin.
 *
 * The form never receives stored secrets, so a secret left blank keeps the
 * value already saved. A connector cannot be switched on until every
 * required credential is filled in.
 *
 * Every save is written to the audit log with the names of the fields that
 * changed. Credential values are never part of it.
 */
class SaveConnectorApp
{
    private const SWITCHES = [
        'enabled',
        'publish_enabled',
        'inbox_enabled',
        'insights_enabled',
        'api_version',
        'review_status',
        'review_notes',
    ];

    public function __construct(
        private ConnectorCatalog $catalog,
        private ConnectorApps $apps,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials  Field name => value, as submitted.
     * @param  array<string, mixed>  $switches  Any of the `connectors` columns an admin may change.
     */
    public function handle(string $platform, array $credentials, array $switches, ?User $by = null): Connector
    {
        $definition = $this->catalog->get($platform)
            ?? throw new InvalidArgumentException("Unknown connector platform [{$platform}].");

        $wasEnabled = false;
        $changedSwitches = [];
        $changedCredentials = ['set' => [], 'removed' => []];

        $connector = DB::transaction(function () use ($definition, $credentials, $switches, $by, &$wasEnabled, &$changedSwitches, &$changedCredentials) {
            $connector = Connector::query()->firstOrNew(['platform' => $definition->platform]);
            $wasEnabled = $connector->exists && $connector->enabled;
            $connector->fill(array_intersect_key($switches, array_flip(self::SWITCHES)));
            $changedSwitches = array_values(array_intersect(self::SWITCHES, array_keys($connector->getDirty())));
            $connector->updated_by = $by?->id;
            $connector->save();

            $app = ConnectorApp::query()
                ->where('platform', $definition->platform)
                ->where('is_active', true)
                ->whereNull('instance_host')
                ->first();

            $app ??= new ConnectorApp([
                'platform' => $definition->platform,
                'label' => 'Production',
                'is_active' => true,
                'created_by' => $by?->id,
            ]);

            $stored = $app->credentials ?? [];
            $hints = $app->credentials_hint ?? [];

            foreach ($definition->credentialFields as $field) {
                if (! array_key_exists($field->name, $credentials)) {
                    continue;
                }

                $value = $credentials[$field->name];
                $value = is_string($value) ? trim($value) : $value;

                if (blank($value)) {
                    // Blank secret = keep; blank anything else = remove.
                    if (! $field->isSecret()) {
                        if (array_key_exists($field->name, $stored)) {
                            $changedCredentials['removed'][] = $field->name;
                        }

                        unset($stored[$field->name]);
                    }

                    continue;
                }

                if (($stored[$field->name] ?? null) !== $value) {
                    $changedCredentials['set'][] = $field->name;
                }

                $stored[$field->name] = $value;

                if ($field->isSecret() && is_string($value)) {
                    $hints[$field->name] = SystemSettings::hintFor($value);
                }
            }

            $app->credentials = $stored;
            $app->credentials_hint = array_filter($hints);
            $app->save();

            return $connector;
        });

        $this->apps->flush();

        // Never leave a connector switched on without working credentials.
        if ($connector->enabled && ! $this->apps->isConfigured($platform)) {
            $connector->update(['enabled' => false]);
            $this->apps->flush();
        }

        Audit::admin('admin.connector.saved', ['connector', $platform], [
            // Names only: what a credential was set to is never recorded.
            'credential_fields_set' => $changedCredentials['set'],
            'credential_fields_removed' => $changedCredentials['removed'],
            'switches_changed' => $changedSwitches,
            'enabled' => $connector->enabled,
        ], summary: $definition->name, by: $by);

        if ($connector->enabled !== $wasEnabled) {
            Audit::admin(
                $connector->enabled ? 'admin.connector.enabled' : 'admin.connector.disabled',
                ['connector', $platform],
                summary: $definition->name,
                by: $by,
            );
        }

        return $connector;
    }

    /**
     * Remove a platform's saved credentials and switch it off.
     */
    public function clear(string $platform, ?User $by = null): void
    {
        DB::transaction(function () use ($platform, $by) {
            ConnectorApp::query()
                ->where('platform', $platform)
                ->where('is_active', true)
                ->whereNull('instance_host')
                ->get()
                ->each(function (ConnectorApp $app) {
                    $app->update(['is_active' => false, 'credentials' => null, 'credentials_hint' => null]);
                    $app->delete();
                });

            $wasEnabled = Connector::query()->whereKey($platform)->where('enabled', true)->exists();

            Connector::query()->whereKey($platform)->update(['enabled' => false, 'updated_by' => $by?->id]);

            $name = $this->catalog->get($platform)->name ?? $platform;

            Audit::admin('admin.connector.cleared', ['connector', $platform], summary: $name, by: $by);

            if ($wasEnabled) {
                Audit::admin('admin.connector.disabled', ['connector', $platform], ['reason' => 'credentials cleared'], summary: $name, by: $by);
            }
        });

        $this->apps->flush();
    }
}
