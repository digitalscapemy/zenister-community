<?php

namespace App\Billing\Data;

/**
 * How a billing request from the workspace ended: done on the spot, or the
 * customer has to visit the gateway first.
 */
final readonly class Outcome
{
    private function __construct(
        public ?string $redirect,
        public string $message,
    ) {}

    public static function done(string $message): self
    {
        return new self(null, $message);
    }

    public static function redirect(string $url, string $message = ''): self
    {
        return new self($url, $message);
    }

    public function needsRedirect(): bool
    {
        return $this->redirect !== null;
    }
}
