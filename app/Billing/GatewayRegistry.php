<?php

namespace App\Billing;

use App\Billing\Contracts\Gateway;
use App\Billing\Exceptions\BillingException;
use App\Billing\Gateways\ChipGateway;
use App\Billing\Gateways\StripeGateway;
use Illuminate\Contracts\Container\Container;

/**
 * The payment gateways Zenister knows, and which of them can take a currency.
 */
class GatewayRegistry
{
    /** @var array<string, class-string<Gateway>> */
    private const KNOWN = [
        'stripe' => StripeGateway::class,
        'chip' => ChipGateway::class,
    ];

    public function __construct(private Container $container) {}

    /**
     * @throws BillingException
     */
    public function get(string $key): Gateway
    {
        if (! isset(self::KNOWN[$key])) {
            throw new BillingException('This payment method is not available.', 'gateway');
        }

        return $this->container->make(self::KNOWN[$key]);
    }

    public function has(string $key): bool
    {
        return isset(self::KNOWN[$key]);
    }

    /**
     * The gateways that can take a payment in `$currency` right now, the
     * preferred one first (config `billing.gateways`).
     *
     * @return list<Gateway>
     */
    public function for(string $currency): array
    {
        $currency = strtoupper($currency);
        $order = config("billing.gateways.{$currency}") ?? config('billing.gateways.*', []);

        $gateways = [];

        foreach ((array) $order as $key) {
            if (! is_string($key) || ! $this->has($key)) {
                continue;
            }

            $gateway = $this->get($key);

            if ($gateway->isConfigured() && $gateway->supportsCurrency($currency)) {
                $gateways[] = $gateway;
            }
        }

        return $gateways;
    }

    /**
     * The gateway to use for a currency: the one asked for when it can take
     * the currency, else the preferred one.
     *
     * @throws BillingException
     */
    public function choose(string $currency, ?string $preferred = null): Gateway
    {
        $available = $this->for($currency);

        if ($available === []) {
            throw new BillingException('Payments in '.strtoupper($currency).' are not set up yet.', 'gateway');
        }

        foreach ($available as $gateway) {
            if ($gateway->key() === $preferred) {
                return $gateway;
            }
        }

        if ($preferred !== null) {
            throw new BillingException('This payment method cannot be used for '.strtoupper($currency).'.', 'gateway');
        }

        return $available[0];
    }
}
