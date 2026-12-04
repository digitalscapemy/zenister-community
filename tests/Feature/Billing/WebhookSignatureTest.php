<?php

use App\Billing\Gateways\ChipSignature;
use App\Billing\Gateways\StripeSignature;
use App\Models\BillingEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\BillingWorld;

/*
| Nothing is read from a webhook that is not signed by its gateway.
*/

beforeEach(function () {
    BillingWorld::boot();
    $this->freezeSecond();
});

describe('Stripe', function () {
    beforeEach(function () {
        $this->body = (string) json_encode([
            'id' => 'evt_1', 'type' => 'customer.created', 'created' => now()->getTimestamp(), 'data' => ['object' => ['id' => 'cus_9', 'object' => 'customer']],
        ]);

        $this->send = fn (array $server) => BillingWorld::raw('/webhooks/stripe', $this->body, $server);
    });

    it('accepts an event signed with the endpoint secret', function () {
        ($this->send)(['HTTP_STRIPE_SIGNATURE' => StripeSignature::header($this->body, BillingWorld::STRIPE_WEBHOOK_SECRET)])->assertOk();

        // Stored, and acknowledged as nothing billing acts on.
        expect(BillingEvent::query()->where(['gateway' => 'stripe', 'event_id' => 'evt_1'])->value('status'))->toBe(BillingEvent::IGNORED);
    });

    it('refuses a missing, wrong or tampered signature', function (Closure $header) {
        ($this->send)(array_filter(['HTTP_STRIPE_SIGNATURE' => $header($this->body)]))->assertUnauthorized();

        expect(BillingEvent::query()->count())->toBe(0);
    })->with([
        'no header' => [fn () => null],
        'another secret' => [fn (string $body) => StripeSignature::header($body, 'whsec_somebody_else')],
        'signed over another body' => [fn (string $body) => StripeSignature::header($body.' ', BillingWorld::STRIPE_WEBHOOK_SECRET)],
        'no timestamp' => [fn (string $body) => 'v1='.StripeSignature::sign($body, time(), BillingWorld::STRIPE_WEBHOOK_SECRET)],
        'the old v0 scheme only' => [fn (string $body) => 't='.time().',v0='.StripeSignature::sign($body, time(), BillingWorld::STRIPE_WEBHOOK_SECRET)],
        'garbage' => [fn () => 'not-a-signature'],
    ]);

    it('refuses a signature older than the tolerance', function () {
        $old = now()->subSeconds(301)->getTimestamp();

        ($this->send)(['HTTP_STRIPE_SIGNATURE' => StripeSignature::header($this->body, BillingWorld::STRIPE_WEBHOOK_SECRET, $old)])->assertUnauthorized();

        $recent = now()->subSeconds(299)->getTimestamp();

        ($this->send)(['HTTP_STRIPE_SIGNATURE' => StripeSignature::header($this->body, BillingWorld::STRIPE_WEBHOOK_SECRET, $recent)])->assertOk();
    });

    it('accepts any one of several v1 signatures while a secret is rolled', function () {
        $t = now()->getTimestamp();
        $header = "t={$t},v1=".StripeSignature::sign($this->body, $t, 'whsec_the_new_one').',v1='.StripeSignature::sign($this->body, $t, BillingWorld::STRIPE_WEBHOOK_SECRET);

        ($this->send)(['HTTP_STRIPE_SIGNATURE' => $header])->assertOk();
    });

    it('answers 503 while no signing secret is set', function () {
        config(['services.stripe.webhook_secret' => null]);

        ($this->send)(['HTTP_STRIPE_SIGNATURE' => StripeSignature::header($this->body, BillingWorld::STRIPE_WEBHOOK_SECRET)])->assertStatus(503);
    });

    it('refuses a signed body that is not an event', function () {
        $body = '{"hello":"world"}';

        BillingWorld::raw('/webhooks/stripe', $body, ['HTTP_STRIPE_SIGNATURE' => StripeSignature::header($body, BillingWorld::STRIPE_WEBHOOK_SECRET)])->assertStatus(400);
    });

    it('never echoes the secret', function () {
        $response = ($this->send)(['HTTP_STRIPE_SIGNATURE' => 't=1,v1=bad']);

        expect($response->getContent())->not->toContain(BillingWorld::STRIPE_WEBHOOK_SECRET);
    });
});

describe('CHIP', function () {
    beforeEach(function () {
        $this->body = (string) json_encode(BillingWorld::chipPurchase('pur_unknown', 'paid', 4900));
    });

    it('accepts a webhook signed with the key saved in admin', function () {
        BillingWorld::raw('/webhooks/chip', $this->body, ['HTTP_X_SIGNATURE' => BillingWorld::chipSign($this->body)])->assertOk();

        // A purchase we never made: stored, nothing done.
        expect(BillingEvent::query()->where('gateway', 'chip')->value('status'))->toBe(BillingEvent::IGNORED);
    });

    it('accepts the public key pasted on one line', function () {
        $pem = BillingWorld::chipKeys()['public'];

        config(['services.chip.webhook_public_key' => str_replace("\n", ' ', trim($pem))]);

        BillingWorld::raw('/webhooks/chip', $this->body, ['HTTP_X_SIGNATURE' => BillingWorld::chipSign($this->body)])->assertOk();
    });

    it('accepts a purchase callback signed with the company key', function () {
        $company = BillingWorld::otherKeys();

        BillingWorld::stub('GET', '*/public_key/', Http::response(json_encode($company['public']), 200, ['Content-Type' => 'application/json']));

        BillingWorld::raw('/webhooks/chip', $this->body, ['HTTP_X_SIGNATURE' => BillingWorld::chipSign($this->body, $company['private'])])->assertOk();

        // Fetched once, then remembered.
        BillingWorld::raw('/webhooks/chip', $this->body, ['HTTP_X_SIGNATURE' => BillingWorld::chipSign($this->body, $company['private'])])->assertOk();

        expect(BillingWorld::sent())->toBe(['GET /api/v1/public_key/']);
    });

    it('refuses a missing, wrong or tampered signature', function (Closure $signature) {
        // The company key is CHIP's own; whoever signed this is not CHIP.
        BillingWorld::stub('GET', '*/public_key/', Http::response(json_encode(BillingWorld::chipKeys()['public'])));

        BillingWorld::raw('/webhooks/chip', $this->body, array_filter(['HTTP_X_SIGNATURE' => $signature($this->body)]))->assertUnauthorized();

        expect(BillingEvent::query()->count())->toBe(0);
    })->with([
        'no header' => [fn () => null],
        'signed by somebody else' => [fn (string $body) => BillingWorld::chipSign($body, BillingWorld::otherKeys()['private'])],
        'signed over another body' => [fn (string $body) => BillingWorld::chipSign($body.' ')],
        'not base64' => [fn () => '%%%'],
    ]);

    it('answers 503 while CHIP is not set up at all', function () {
        config(['services.chip.webhook_public_key' => null, 'services.chip.api_key' => null, 'services.chip.brand_id' => null]);
        Cache::flush();

        BillingWorld::raw('/webhooks/chip', $this->body, ['HTTP_X_SIGNATURE' => BillingWorld::chipSign($this->body)])->assertStatus(503);
    });

    it('checks an RSA signature over the raw body', function () {
        $keys = BillingWorld::chipKeys();

        expect(ChipSignature::isValid('{"a":1}', BillingWorld::chipSign('{"a":1}'), $keys['public']))->toBeTrue()
            ->and(ChipSignature::isValid('{"a": 1}', BillingWorld::chipSign('{"a":1}'), $keys['public']))->toBeFalse()
            ->and(ChipSignature::isValid('{"a":1}', BillingWorld::chipSign('{"a":1}'), 'not a key'))->toBeFalse()
            ->and(ChipSignature::isValid('{"a":1}', '', $keys['public']))->toBeFalse();
    });
});

it('has no webhook for a gateway it does not know', function () {
    BillingWorld::raw('/webhooks/paypal', '{}')->assertNotFound();
});
