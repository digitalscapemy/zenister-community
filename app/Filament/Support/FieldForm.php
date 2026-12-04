<?php

namespace App\Filament\Support;

use App\Settings\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;

/**
 * Turns App\Settings\Field definitions into form components, for the
 * Connectors and Integrations pages.
 *
 * Secrets are write-only: the input is never filled with the stored value.
 * It shows a masked hint instead, and leaving it blank keeps what is saved.
 */
class FieldForm
{
    /**
     * @param  list<Field>  $fields
     * @param  array<string, bool>  $stored  Field name => whether a value is saved.
     * @param  array<string, string|null>  $hints  Field name => last characters of a saved secret.
     * @return list<Component>
     */
    public static function components(array $fields, array $stored = [], array $hints = []): array
    {
        return array_map(
            fn (Field $field): Component => self::component($field, $stored[$field->name] ?? false, $hints[$field->name] ?? null),
            $fields,
        );
    }

    /**
     * The values a form may be filled with: everything except secrets.
     *
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function fillable(array $fields, array $values): array
    {
        $state = [];

        foreach ($fields as $field) {
            if ($field->isSecret()) {
                continue;
            }

            $state[$field->name] = $values[$field->name] ?? $field->default;
        }

        return $state;
    }

    /**
     * A read-only value with a copy button, for URLs to paste elsewhere.
     */
    public static function copyable(string $name, string $label, string $value): TextEntry
    {
        return TextEntry::make($name)
            ->label($label)
            ->state($value)
            ->copyable()
            ->copyMessage('Copied')
            ->fontFamily('mono');
    }

    public static function mask(?string $hint): string
    {
        return '••••••••'.($hint ?? '');
    }

    private static function component(Field $field, bool $isStored, ?string $hint): Component
    {
        if ($field->type === Field::TOGGLE) {
            return Toggle::make($field->name)
                ->label($field->label)
                ->helperText($field->help);
        }

        if ($field->type === Field::SELECT) {
            return Select::make($field->name)
                ->label($field->label)
                ->options($field->options)
                ->helperText($field->help)
                ->required($field->required)
                ->native(false);
        }

        $input = TextInput::make($field->name)
            ->label($field->label)
            ->maxLength(2000);

        if ($field->isSecret()) {
            return $input
                ->password()
                ->autocomplete('new-password')
                ->placeholder($isStored ? self::mask($hint) : null)
                ->helperText($isStored
                    ? trim('Saved. Leave blank to keep the current value. '.$field->help)
                    : $field->help)
                // Only required until a value has been saved once.
                ->required($field->required && ! $isStored);
        }

        return $input
            ->url($field->type === Field::URL)
            ->email($field->type === Field::EMAIL)
            ->helperText($field->help)
            ->required($field->required);
    }
}
