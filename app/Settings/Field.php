<?php

namespace App\Settings;

/**
 * One admin-editable value: an integration key or a connector app credential.
 * The admin forms are generated from these, so a new field needs no UI work.
 */
final class Field
{
    public const TEXT = 'text';

    public const SECRET = 'secret';

    public const URL = 'url';

    public const EMAIL = 'email';

    public const TOGGLE = 'toggle';

    public const SELECT = 'select';

    public bool $required = false;

    public ?string $help = null;

    /** Config path this value overrides, e.g. "services.google.client_id". */
    public ?string $config = null;

    /**
     * Translate the stored value before it is written to config. A stored
     * value missing from the map leaves config alone.
     *
     * @var array<int|string, mixed>|null
     */
    public ?array $configMap = null;

    /** @var array<string, string> */
    public array $options = [];

    public mixed $default = null;

    private function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly string $type,
    ) {}

    public static function text(string $name, string $label): self
    {
        return new self($name, $label, self::TEXT);
    }

    /**
     * A value that is never shown again once saved.
     */
    public static function secret(string $name, string $label): self
    {
        return new self($name, $label, self::SECRET);
    }

    public static function url(string $name, string $label): self
    {
        return new self($name, $label, self::URL);
    }

    public static function email(string $name, string $label): self
    {
        return new self($name, $label, self::EMAIL);
    }

    public static function toggle(string $name, string $label): self
    {
        return new self($name, $label, self::TOGGLE);
    }

    /**
     * @param  array<string, string>  $options
     */
    public static function select(string $name, string $label, array $options): self
    {
        $field = new self($name, $label, self::SELECT);
        $field->options = $options;

        return $field;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function help(string $help): self
    {
        $this->help = $help;

        return $this;
    }

    /**
     * @param  array<int|string, mixed>|null  $map
     */
    public function config(string $path, ?array $map = null): self
    {
        $this->config = $path;
        $this->configMap = $map;

        return $this;
    }

    public function default(mixed $default): self
    {
        $this->default = $default;

        return $this;
    }

    public function isSecret(): bool
    {
        return $this->type === self::SECRET;
    }

    public function isToggle(): bool
    {
        return $this->type === self::TOGGLE;
    }
}
