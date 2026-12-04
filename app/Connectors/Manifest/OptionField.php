<?php

namespace App\Connectors\Manifest;

/**
 * One platform option of a post for a channel (`post_targets.options`): the
 * board of a Pin, who may reply on X, the title of a LinkedIn document. The
 * composer draws its per-channel panel from these; the connector's `plan()`
 * has the final word on the values.
 */
final readonly class OptionField
{
    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const URL = 'url';

    public const NUMBER = 'number';

    /** A switch, stored as true or false. */
    public const BOOLEAN = 'boolean';

    /** A local date and time without a zone, stored as `YYYY-MM-DDTHH:MM` (the start of an event at a shop). */
    public const DATETIME = 'datetime';

    /** One of `choices`. */
    public const SELECT = 'select';

    /** A list of short strings (tags). */
    public const TAGS = 'tags';

    /** One item of `Publisher::resources($resource)`, stored by its `id`. */
    public const RESOURCE = 'resource';

    /**
     * @param  string  $name  The key in the target's options.
     * @param  int|null  $max  Longest text (characters), or most tags.
     * @param  array<string, string>  $choices  Value => label, for `select`.
     * @param  string|null  $resource  The kind to ask `Publisher::resources()` for, for `resource`.
     * @param  string|null  $dependsOn  Another option whose value is sent as a parameter when listing the resource.
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $type = self::TEXT,
        public bool $required = false,
        public ?int $max = null,
        public array $choices = [],
        public ?string $resource = null,
        public ?string $dependsOn = null,
        public ?string $help = null,
    ) {}

    /**
     * @return array{name: string, label: string, type: string, required: bool, max: int|null, choices: list<array{value: string, label: string}>, resource: string|null, depends_on: string|null, help: string|null}
     */
    public function toArray(): array
    {
        $choices = [];

        foreach ($this->choices as $value => $label) {
            $choices[] = ['value' => (string) $value, 'label' => $label];
        }

        return [
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->required,
            'max' => $this->max,
            'choices' => $choices,
            'resource' => $this->resource,
            'depends_on' => $this->dependsOn,
            'help' => $this->help,
        ];
    }
}
