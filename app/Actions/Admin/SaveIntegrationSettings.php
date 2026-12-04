<?php

namespace App\Actions\Admin;

use App\Audit\Audit;
use App\Models\User;
use App\Settings\Integration;
use App\Settings\SystemSettings;

/**
 * Save one integration's settings from /admin.
 *
 * The form never receives stored secrets, so a secret left blank keeps the
 * value already saved. A blank non-secret field removes the stored value,
 * and config falls back to .env.
 *
 * The audit log gets the names of the fields that changed, never their values.
 */
class SaveIntegrationSettings
{
    public function __construct(private SystemSettings $settings) {}

    /**
     * @param  array<string, mixed>  $input  Field name => value, as submitted.
     */
    public function handle(Integration $integration, array $input, ?User $by = null): void
    {
        $values = [];

        foreach ($integration->fields as $field) {
            if (! array_key_exists($field->name, $input)) {
                continue;
            }

            $value = $input[$field->name];
            $value = is_string($value) ? trim($value) : $value;

            if ($field->isSecret() && blank($value)) {
                continue;
            }

            $values[$integration->key($field->name)] = $field->isToggle() ? (bool) $value : $value;
        }

        $changed = [];

        foreach ($values as $key => $value) {
            $stored = $this->settings->get($key);

            if (blank($value) ? $this->settings->has($key) : $stored !== $value) {
                $changed[] = substr($key, strlen($integration->group) + 1);
            }
        }

        $this->settings->put($values, $by);

        if ($changed === []) {
            return;
        }

        $changes = ['fields_changed' => $changed];
        $toggle = $integration->toggle();

        if ($toggle !== null && in_array($toggle->name, $changed, true)) {
            $changes['enabled'] = (bool) $values[$integration->key($toggle->name)];
        }

        Audit::admin('admin.integration.saved', ['integration', $integration->group], $changes, summary: $integration->name, by: $by);
    }

    /**
     * Remove everything saved for the integration.
     */
    public function clear(Integration $integration, ?User $by = null): void
    {
        $cleared = array_values(array_filter(
            array_map(fn ($field) => $field->name, $integration->fields),
            fn (string $name) => $this->settings->has($integration->key($name)),
        ));

        $this->settings->forget(...array_map(
            fn ($field) => $integration->key($field->name),
            $integration->fields,
        ));

        Audit::admin('admin.integration.cleared', ['integration', $integration->group], ['fields_cleared' => $cleared], summary: $integration->name, by: $by);
    }
}
