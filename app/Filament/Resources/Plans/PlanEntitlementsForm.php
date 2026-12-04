<?php

namespace App\Filament\Resources\Plans;

use App\Connectors\ConnectorCatalog;
use App\Connectors\ConnectorDefinition;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Entitlements\TeamEntitlements;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The form for `plans.entitlements`, generated from the Limit and Feature
 * enums so a new entitlement shows up here without touching this file.
 *
 * Entitlement keys contain dots ("channels.max"), which a form would read
 * as nesting. Each key therefore gets a flat field name, and this class
 * converts between the two.
 */
class PlanEntitlementsForm
{
    private const PREFIX = 'ent__';

    private const ALL_CONNECTORS = 'connectors_all';

    private const CONNECTOR_LIST = 'connectors_list';

    /**
     * @return list<Component>
     */
    public static function limitFields(): array
    {
        return array_map(
            fn (Limit $limit): TextInput => TextInput::make(self::field($limit->value))
                ->label(ucfirst($limit->label()))
                ->suffix($limit === Limit::MediaStorage ? 'GB' : null)
                ->numeric()
                ->integer()
                ->minValue(0)
                ->placeholder('Unlimited'),
            Limit::cases(),
        );
    }

    /**
     * @return list<Component>
     */
    public static function featureFields(): array
    {
        return array_map(
            fn (Feature $feature): Toggle => Toggle::make(self::field($feature->value))
                ->label($feature->label()),
            Feature::cases(),
        );
    }

    /**
     * @return list<Component>
     */
    public static function connectorFields(): array
    {
        return [
            Toggle::make(self::ALL_CONNECTORS)
                ->label('Every connector')
                ->helperText('Includes connectors added later.')
                ->live(),
            CheckboxList::make(self::CONNECTOR_LIST)
                ->label('Connectors in this plan')
                ->options(fn (): array => collect(app(ConnectorCatalog::class)->all())
                    ->map(fn (ConnectorDefinition $definition): string => $definition->name)
                    ->all())
                ->columns(3)
                ->visible(fn (Get $get): bool => ! $get(self::ALL_CONNECTORS)),
        ];
    }

    /**
     * Spread stored entitlements over the flat form fields.
     *
     * @param  array<string, mixed>  $entitlements
     * @return array<string, mixed>
     */
    public static function toForm(array $entitlements): array
    {
        $state = [];

        foreach (Limit::cases() as $limit) {
            // A key nobody defines is denied, which is what 0 shows.
            $state[self::field($limit->value)] = array_key_exists($limit->value, $entitlements)
                ? $entitlements[$limit->value]
                : 0;
        }

        foreach (Feature::cases() as $feature) {
            $state[self::field($feature->value)] = ($entitlements[$feature->value] ?? false) === true;
        }

        $connectors = $entitlements[TeamEntitlements::CONNECTORS] ?? [];

        $state[self::ALL_CONNECTORS] = $connectors === '*';
        $state[self::CONNECTOR_LIST] = is_array($connectors) ? array_values($connectors) : [];

        return $state;
    }

    /**
     * Build `plans.entitlements` from submitted form data, and drop the
     * helper fields from it. Keys this form does not know are kept.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    public static function fromForm(array $data, array $existing = []): array
    {
        $entitlements = $existing;

        foreach (Limit::cases() as $limit) {
            $value = $data[self::field($limit->value)] ?? null;

            $entitlements[$limit->value] = blank($value) ? null : max(0, (int) $value);
        }

        foreach (Feature::cases() as $feature) {
            $entitlements[$feature->value] = (bool) ($data[self::field($feature->value)] ?? false);
        }

        $entitlements[TeamEntitlements::CONNECTORS] = ($data[self::ALL_CONNECTORS] ?? false)
            ? '*'
            : array_values(array_intersect(
                app(ConnectorCatalog::class)->platforms(),
                (array) ($data[self::CONNECTOR_LIST] ?? []),
            ));

        foreach (array_keys($data) as $key) {
            if (str_starts_with($key, self::PREFIX) || in_array($key, [self::ALL_CONNECTORS, self::CONNECTOR_LIST], true)) {
                unset($data[$key]);
            }
        }

        $data['entitlements'] = $entitlements;

        return $data;
    }

    public static function field(string $key): string
    {
        return self::PREFIX.str_replace('.', '__', $key);
    }
}
