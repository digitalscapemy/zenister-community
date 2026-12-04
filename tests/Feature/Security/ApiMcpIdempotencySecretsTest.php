<?php

use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\UsesApi;

uses(UsesApi::class);

/*
| `Idempotency-Key` remembers the first answer for 24 hours. Some answers
| hold a secret that is otherwise shown once (a webhook endpoint's
| `secret`, an upload link's address with its token): what is remembered
| is stored encrypted, never readable in `api_idempotency_keys`.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    SafeHttp::resolveUsing(fn (string $host) => ['93.184.216.34']);

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->key = $this->apiKey($this->user, $this->team);
});

it('does not keep a webhook secret readable in the idempotency table, and still replays it', function () {
    $body = ['url' => 'https://hooks.example.com/zenister', 'events' => ['post.published']];
    $headers = ['Idempotency-Key' => 'make-endpoint-1'];

    $first = $this->api($this->key, 'POST', 'webhooks', $body, $headers)->assertCreated();
    $secret = $first->json('secret');

    expect($secret)->toStartWith('whsec_');

    $stored = (string) DB::table('api_idempotency_keys')->where('key', 'make-endpoint-1')->value('response_body');

    expect($stored)->not->toBe('')
        ->and($stored)->not->toContain($secret)
        ->and($stored)->not->toContain('whsec_')
        // Compared decoded: a secret with a "/" is written "\/" in JSON.
        ->and(json_decode(Crypt::decryptString($stored), true)['secret'] ?? null)->toBe($secret);

    $this->api($this->key, 'POST', 'webhooks', $body, $headers)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('secret', $secret)
        ->assertJsonPath('id', $first->json('id'));
});

it('does not keep an upload link token readable in the idempotency table', function () {
    $first = $this->api($this->key, 'POST', 'media/upload_links', ['max_files' => 1], ['Idempotency-Key' => 'link-1'])->assertCreated();

    parse_str((string) parse_url((string) $first->json('url'), PHP_URL_QUERY), $query);

    expect($query['t'] ?? '')->not->toBe('');

    $stored = (string) DB::table('api_idempotency_keys')->where('key', 'link-1')->value('response_body');

    expect($stored)->not->toContain($query['t']);
});

it('never replays an answer to a key of another workspace', function () {
    [$other, $otherTeam] = $this->apiWorkspace();
    $otherKey = $this->apiKey($other, $otherTeam);

    $body = ['url' => 'https://hooks.example.com/zenister', 'events' => ['post.published']];
    $headers = ['Idempotency-Key' => 'shared-guess'];

    $mine = $this->api($this->key, 'POST', 'webhooks', $body, $headers)->assertCreated();
    $theirs = $this->api($otherKey, 'POST', 'webhooks', $body, $headers)->assertCreated();

    expect($theirs->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($theirs->json('id'))->not->toBe($mine->json('id'))
        ->and($theirs->json('secret'))->not->toBe($mine->json('secret'));
});
