<?php

namespace App\Support;

/**
 * The hosted edition (zenister.ai) adds a private `cloud/` folder on top of
 * this repository: the marketing site, the public blog, real prices and
 * brand content. Everything else is the open-source core.
 *
 * The core asks here whether that folder is installed, and whether billing
 * is on. A self-hosted copy has no `cloud/` folder, so it runs with no
 * plan limits and no billing screens unless SELF_HOSTED=false says otherwise.
 */
final class Cloud
{
    public const PROVIDER = 'Zenister\\Cloud\\CloudServiceProvider';

    /**
     * Whether the private cloud edition is installed.
     */
    public static function installed(): bool
    {
        return class_exists(self::PROVIDER);
    }

    /**
     * Whether this copy is self-hosted: every plan limit is lifted and the
     * billing screens are hidden.
     */
    public static function selfHosted(): bool
    {
        return (bool) config('zenister.self_hosted', ! self::installed());
    }

    /**
     * Whether plans, checkout and invoices are in use.
     */
    public static function billingEnabled(): bool
    {
        return ! self::selfHosted();
    }
}
