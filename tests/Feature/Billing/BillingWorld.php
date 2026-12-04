<?php

namespace Tests\Feature\Billing;

use App\Billing\Gateways\StripeSignature;
use App\Entitlements\Limit;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Team;
use App\Models\User;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/**
 * What the billing tests share: plans with prices, gateway keys, fake
 * gateways, and webhooks signed the way Stripe and CHIP sign them.
 *
 * No request ever leaves the test: every gateway call is answered by a stub
 * set with stub(), and a call without one fails the test.
 */
final class BillingWorld
{
    public const STRIPE_WEBHOOK_SECRET = 'whsec_test_0123456789abcdef';

    /** @var array<string, mixed> "METHOD pattern" => response */
    private static array $stubs = [];

    /** @var array{private: string, public: string}|null */
    private static ?array $chipKeys = null;

    /** @var array{private: string, public: string}|null */
    private static ?array $otherKeys = null;

    /**
     * Start a test: no stubs, gateways configured, stray requests refused.
     */
    public static function boot(bool $stripe = true, bool $chip = true): void
    {
        self::$stubs = [];

        config([
            'services.stripe.secret' => $stripe ? 'sk_test_zenister' : null,
            'services.stripe.key' => $stripe ? 'pk_test_zenister' : null,
            'services.stripe.webhook_secret' => $stripe ? self::STRIPE_WEBHOOK_SECRET : null,
            'services.stripe.mode' => 'test',
            'services.chip.brand_id' => $chip ? 'brand-123' : null,
            'services.chip.api_key' => $chip ? 'chip-test-key' : null,
            'services.chip.webhook_public_key' => $chip ? self::chipKeys()['public'] : null,
            'billing.tax.rate' => 0,
        ]);

        Http::preventStrayRequests();

        Http::fake(function (Request $request) {
            foreach (self::$stubs as $key => $response) {
                [$method, $pattern] = explode(' ', $key, 2);

                if ($request->method() === $method && Str::is($pattern, strtok($request->url(), '?'))) {
                    $response = $response instanceof Closure ? $response($request) : $response;

                    return is_array($response) ? Http::response($response) : $response;
                }
            }

            throw new RuntimeException("No stub for {$request->method()} {$request->url()}");
        });
    }

    /**
     * Answer a gateway call. Setting the same call again replaces the answer.
     *
     * @param  array<string, mixed>|Closure|mixed  $response  JSON for a 200, a closure given the request, or an Http::response().
     */
    public static function stub(string $method, string $pattern, mixed $response): void
    {
        // Newest first, so a specific stub set later wins over a broad one.
        self::$stubs = ["{$method} {$pattern}" => $response] + self::$stubs;
    }

    /**
     * Two paid plans above the seeded free one, priced in MYR and USD.
     *
     * @return array{pro: Plan, team: Plan, prices: array<string, PlanPrice>}
     */
    public static function plans(int $trialDays = 14): array
    {
        $pro = Plan::factory()->withEntitlements([Limit::Channels->value => 10])->create(['key' => 'pro', 'name' => 'Pro', 'tier' => 1, 'trial_days' => $trialDays, 'sort' => 1]);
        $team = Plan::factory()->withEntitlements([Limit::Channels->value => 30])->create(['key' => 'team', 'name' => 'Team', 'tier' => 2, 'trial_days' => 0, 'sort' => 2]);

        $prices = [];

        foreach ([
            'pro.MYR.month' => [$pro, 4900], 'pro.MYR.year' => [$pro, 49000], 'pro.USD.month' => [$pro, 1200], 'pro.USD.year' => [$pro, 12000],
            'team.MYR.month' => [$team, 9900], 'team.MYR.year' => [$team, 99000], 'team.USD.month' => [$team, 2400], 'team.USD.year' => [$team, 24000],
        ] as $key => [$plan, $amount]) {
            [, $currency, $interval] = explode('.', $key);

            $prices[$key] = PlanPrice::factory()->create([
                'plan_id' => $plan->id, 'currency' => $currency, 'interval' => $interval, 'amount_minor' => $amount,
            ])->setRelation('plan', $plan);
        }

        return ['pro' => $pro, 'team' => $team, 'prices' => $prices];
    }

    /**
     * A user and the workspace they own.
     *
     * @return array{0: User, 1: Team}
     */
    public static function owner(): array
    {
        $user = User::factory()->create();

        return [$user, $user->currentTeam];
    }

    /*
    |--------------------------------------------------------------------------
    | Stripe
    |--------------------------------------------------------------------------
    */

    /**
     * Send a Stripe webhook, signed as Stripe signs it.
     *
     * @param  array<string, mixed>  $object
     */
    public static function stripe(string $type, array $object, ?string $id = null, ?int $created = null): TestResponse
    {
        $body = (string) json_encode([
            'id' => $id ?? 'evt_'.Str::random(16),
            'object' => 'event',
            'type' => $type,
            'created' => $created ?? now()->getTimestamp(),
            'data' => ['object' => $object],
        ]);

        return self::raw('/webhooks/stripe', $body, [
            'HTTP_STRIPE_SIGNATURE' => StripeSignature::header($body, self::STRIPE_WEBHOOK_SECRET, now()->getTimestamp()),
        ]);
    }

    /**
     * A Stripe subscription object.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function stripeSubscription(Team $team, PlanPrice $price, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 'sub_1',
            'object' => 'subscription',
            'customer' => 'cus_1',
            'status' => 'active',
            'cancel_at_period_end' => false,
            'current_period_start' => now()->getTimestamp(),
            'current_period_end' => now()->addMonthNoOverflow()->getTimestamp(),
            'schedule' => null,
            'metadata' => ['team_id' => (string) $team->id, 'plan_price_id' => $price->id],
            'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_'.$price->plan->key.'_'.$price->interval]]]],
            'default_payment_method' => ['id' => 'pm_1', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030]],
        ], $overrides);
    }

    /**
     * A Stripe invoice object.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function stripeInvoice(string $id, int $total, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'object' => 'invoice',
            'customer' => 'cus_1',
            'subscription' => 'sub_1',
            'status' => 'paid',
            'billing_reason' => 'subscription_cycle',
            'currency' => 'usd',
            'subtotal' => $total,
            'total' => $total,
            'tax' => 0,
            'amount_paid' => $total,
            'amount_due' => $total,
            'payment_intent' => 'pi_'.$id,
            'charge' => 'ch_'.$id,
            'hosted_invoice_url' => "https://invoice.stripe.com/i/{$id}",
            'total_discount_amounts' => [],
            'status_transitions' => ['paid_at' => now()->getTimestamp()],
            'lines' => ['data' => [[
                'description' => '1 x Zenister plan',
                'amount' => $total,
                'period' => ['start' => now()->getTimestamp(), 'end' => now()->addMonthNoOverflow()->getTimestamp()],
            ]]],
        ], $overrides);
    }

    /**
     * The usual answers of Stripe's API for making a customer, a price and
     * a Checkout Session.
     */
    public static function stubStripeCheckout(string $session = 'cs_1'): void
    {
        self::stub('POST', '*/v1/customers', ['id' => 'cus_1']);
        self::stub('POST', '*/v1/prices', fn (Request $request) => ['id' => 'price_'.Str::random(8), 'unit_amount' => $request['unit_amount']]);
        self::stub('POST', '*/v1/checkout/sessions', ['id' => $session, 'url' => "https://checkout.stripe.com/c/{$session}"]);
    }

    /*
    |--------------------------------------------------------------------------
    | CHIP
    |--------------------------------------------------------------------------
    */

    /**
     * Send a CHIP webhook, signed as CHIP signs it.
     *
     * @param  array<string, mixed>  $purchase
     */
    public static function chip(array $purchase, ?string $privateKey = null): TestResponse
    {
        $body = (string) json_encode($purchase);

        return self::raw('/webhooks/chip', $body, ['HTTP_X_SIGNATURE' => self::chipSign($body, $privateKey)]);
    }

    public static function chipSign(string $body, ?string $privateKey = null): string
    {
        openssl_sign($body, $signature, $privateKey ?? self::chipKeys()['private'], OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    /**
     * A CHIP purchase object.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function chipPurchase(string $id, string $status, int $total, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'type' => 'purchase',
            'event_type' => match ($status) {
                'paid' => 'purchase.paid',
                'error' => 'purchase.payment_failure',
                'preauthorized' => 'purchase.preauthorized',
                'refunded' => 'purchase.refunded',
                default => 'purchase.'.$status,
            },
            'status' => $status,
            'client_id' => 'client-1',
            'is_recurring_token' => $status === 'paid' || $status === 'preauthorized',
            'reference' => 'ref',
            'checkout_url' => "https://gate.chip-in.asia/p/{$id}/",
            'purchase' => ['currency' => 'MYR', 'total' => $total],
            'payment' => $status === 'paid' ? ['amount' => $total, 'currency' => 'MYR', 'paid_on' => now()->getTimestamp()] : null,
            'transaction_data' => [
                'payment_method' => 'visa',
                'extra' => ['masked_pan' => '411111******1111', 'expiry_month' => 12, 'expiry_year' => 30],
                'attempts' => $status === 'error' ? [['error' => ['code' => 'insufficient_funds', 'message' => 'Insufficient funds']]] : [],
            ],
        ], $overrides);
    }

    /**
     * The key pair "CHIP" signs webhooks with in tests.
     *
     * @return array{private: string, public: string}
     */
    public static function chipKeys(): array
    {
        return self::$chipKeys ??= self::keyPair();
    }

    /**
     * A second key pair: CHIP's company key, or somebody who is not CHIP.
     *
     * @return array{private: string, public: string}
     */
    public static function otherKeys(): array
    {
        return self::$otherKeys ??= self::keyPair();
    }

    /**
     * @return array{private: string, public: string}
     */
    private static function keyPair(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        if ($key === false) {
            throw new RuntimeException('Could not make an RSA key for the test.');
        }

        openssl_pkey_export($key, $private);

        return ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
    }

    /**
     * POST a raw body, byte for byte, so a signature over it holds.
     *
     * @param  array<string, string>  $server
     */
    public static function raw(string $uri, string $body, array $server = []): TestResponse
    {
        return test()->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'application/json', ...$server], $body);
    }

    /**
     * Requests sent to a gateway so far, as "METHOD path" strings.
     *
     * @return list<string>
     */
    public static function sent(): array
    {
        return Http::recorded()
            ->map(fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))
            ->values()
            ->all();
    }
}
