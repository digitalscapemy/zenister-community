<?php

namespace App\Enums;

use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * The accounts people can sign in with. Credentials come from
 * `config('services.{provider}')`, which /admin → Integrations can override.
 */
enum SocialProvider: string
{
    case Google = 'google';
    case GitHub = 'github';

    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::GitHub => 'GitHub',
        };
    }

    /**
     * Sign-in is offered only when an admin switched it on and a client ID is set.
     */
    public function isAvailable(): bool
    {
        return (bool) config("services.{$this->value}.enabled")
            && filled(config("services.{$this->value}.client_id"));
    }

    /**
     * The least we need: who they are and their email address.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        return match ($this) {
            self::Google => ['openid', 'profile', 'email'],
            self::GitHub => ['user:email'],
        };
    }

    /**
     * Whether the provider vouches that this person owns the email address.
     *
     * Google says so in `email_verified`. For GitHub, Socialite replaces the
     * email with the primary *verified* address from the emails API when the
     * `user:email` scope is requested (and with null when there is none), so
     * any email we receive from it is verified.
     */
    public function emailIsVerified(SocialiteUser $user): bool
    {
        if (blank($user->getEmail())) {
            return false;
        }

        return match ($this) {
            self::Google => $user instanceof AbstractUser && ($user->getRaw()['email_verified'] ?? false) === true,
            self::GitHub => true,
        };
    }

    /**
     * The providers that can be used right now.
     *
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $provider) => $provider->isAvailable()));
    }
}
