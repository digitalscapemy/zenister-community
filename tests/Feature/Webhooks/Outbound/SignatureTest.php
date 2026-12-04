<?php

use App\Webhooks\WebhookEvents;
use App\Webhooks\WebhookSignature;

/*
| The published example of the Standard Webhooks specification: this
| secret, ID, timestamp and body must give exactly this signature.
*/
const VECTOR_SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
const VECTOR_ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
const VECTOR_TIMESTAMP = 1614265330;
const VECTOR_BODY = '{"test": 2432232314}';
const VECTOR_SIGNATURE = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

it('signs the Standard Webhooks reference vector correctly', function () {
    expect(WebhookSignature::sign(VECTOR_SECRET, VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY))->toBe(VECTOR_SIGNATURE);
});

it('builds the three headers', function () {
    expect(WebhookSignature::headers([VECTOR_SECRET], VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY))->toBe([
        'webhook-id' => VECTOR_ID,
        'webhook-timestamp' => '1614265330',
        'webhook-signature' => VECTOR_SIGNATURE,
    ]);
});

it('signs with the bytes behind the secret, over the id, the timestamp and the raw body', function () {
    $signature = WebhookSignature::sign(VECTOR_SECRET, VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY);

    expect(WebhookSignature::sign(VECTOR_SECRET, VECTOR_ID, VECTOR_TIMESTAMP, '{"test":2432232314}'))->not->toBe($signature)
        ->and(WebhookSignature::sign(VECTOR_SECRET, VECTOR_ID, VECTOR_TIMESTAMP + 1, VECTOR_BODY))->not->toBe($signature)
        ->and(WebhookSignature::sign(VECTOR_SECRET, 'msg_other', VECTOR_TIMESTAMP, VECTOR_BODY))->not->toBe($signature)
        ->and(WebhookSignature::sign(WebhookSignature::newSecret(), VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY))->not->toBe($signature);
});

it('carries one signature per secret while a secret is rotated out', function () {
    $new = WebhookSignature::newSecret();

    $header = WebhookSignature::headers([$new, VECTOR_SECRET], VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY)['webhook-signature'];

    expect(explode(' ', $header))->toHaveCount(2)
        ->and($header)->toEndWith(' '.VECTOR_SIGNATURE)
        ->and(WebhookSignature::verify($new, VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY, $header))->toBeTrue()
        ->and(WebhookSignature::verify(VECTOR_SECRET, VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY, $header))->toBeTrue()
        ->and(WebhookSignature::verify(WebhookSignature::newSecret(), VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY, $header))->toBeFalse();
});

it('makes whsec_ secrets with 24 random bytes', function () {
    $secret = WebhookSignature::newSecret();

    expect($secret)->toStartWith('whsec_')
        ->and(strlen((string) base64_decode(substr($secret, 6), true)))->toBe(24)
        ->and(WebhookSignature::newSecret())->not->toBe($secret);
});

it('refuses to sign with something that is not a webhook secret', function (string $secret) {
    expect(fn () => WebhookSignature::sign($secret, VECTOR_ID, VECTOR_TIMESTAMP, VECTOR_BODY))->toThrow(InvalidArgumentException::class);
})->with(['no prefix' => 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'empty key' => 'whsec_', 'not base64' => 'whsec_***']);

it('writes the envelope of the API contract', function () {
    $this->freezeSecond();

    $body = WebhookEvents::envelope('evt_01abc', 'post.published', 7, ['post' => ['id' => 'p1', 'text' => 'Kopi & roti / café']]);

    expect(json_decode($body, true))->toBe([
        'id' => 'evt_01abc',
        'type' => 'post.published',
        'created_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'workspace_id' => 7,
        'livemode' => true,
        'test' => false,
        'data' => ['post' => ['id' => 'p1', 'text' => 'Kopi & roti / café']],
    ])
        // Slashes and non-ASCII letters are sent as they are.
        ->and($body)->toContain('Kopi & roti / café')
        ->and(WebhookEvents::newEventId())->toMatch('/^evt_[0-9a-z]{26}$/');
});
