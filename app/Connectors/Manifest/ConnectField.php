<?php

namespace App\Connectors\Manifest;

/**
 * One thing the person types to connect (a handle, a server, a site URL).
 * The connect dialog is drawn from these.
 */
final readonly class ConnectField
{
    public const TEXT = 'text';

    public const PASSWORD = 'password';

    public const URL = 'url';

    public function __construct(
        public string $name,
        public string $label,
        public string $type = self::TEXT,
        public bool $required = true,
        public ?string $placeholder = null,
        public ?string $help = null,
    ) {}

    /**
     * @return array{name: string, label: string, type: string, required: bool, placeholder: string|null, help: string|null}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->required,
            'placeholder' => $this->placeholder,
            'help' => $this->help,
        ];
    }
}
