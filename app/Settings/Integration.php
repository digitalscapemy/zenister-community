<?php

namespace App\Settings;

/**
 * A system service configured from /admin (sign-in provider, mail, billing
 * gateway, storage, ...). `group` is the `system_settings.group` value and
 * the prefix of every key in it: "{group}.{field}".
 */
final readonly class Integration
{
    /**
     * @param  list<Field>  $fields
     * @param  array<string, string>  $urls  Label => path, shown ready to copy (callback and webhook URLs).
     */
    public function __construct(
        public string $group,
        public string $name,
        public string $description,
        public array $fields,
        public array $urls = [],
        public ?string $consoleUrl = null,
        public ?string $note = null,
    ) {}

    public function key(string $field): string
    {
        return "{$this->group}.{$field}";
    }

    public function field(string $name): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The on/off switch of this integration, if it has one.
     */
    public function toggle(): ?Field
    {
        return $this->field('enabled');
    }
}
