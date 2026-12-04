<?php

use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;

uses(ConnectsChannels::class);

afterEach(fn () => SafeHttp::resolveUsing(null));

it('accepts a public https address and pins the checked addresses', function () {
    $this->fakeDns(['blog.example.org' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']]);

    expect(SafeHttp::inspect('https://Blog.Example.org/wp-json/'))->toBe([
        'host' => 'blog.example.org',
        'ips' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
    ]);

    $options = SafeHttp::pending('https://blog.example.org/')->getOptions();

    expect($options['allow_redirects'])->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['blog.example.org:443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]'])
        ->and($options['timeout'])->toBe(SafeHttp::TIMEOUT)
        ->and($options['connect_timeout'])->toBe(SafeHttp::CONNECT_TIMEOUT);
});

it('refuses addresses that are not plain public https', function (string $url) {
    $this->fakeDns();

    expect(fn () => SafeHttp::inspect($url))->toThrow(UnsafeUrlException::class);
})->with([
    'http' => 'http://blog.example.org',
    'ftp' => 'ftp://blog.example.org',
    'no scheme' => 'blog.example.org',
    'credentials in the address' => 'https://user:pass@blog.example.org',
    'another port' => 'https://blog.example.org:8443',
    'ipv4 literal' => 'https://93.184.216.34',
    'private ipv4 literal' => 'https://10.0.0.5',
    'ipv6 literal' => 'https://[::1]',
    'localhost' => 'https://localhost',
    'single label' => 'https://intranet',
    'dot local' => 'https://printer.local',
    'dot internal' => 'https://metadata.google.internal',
    'decimal ip' => 'https://2130706433',
]);

it('refuses a host that resolves to a private, loopback or link-local address', function (string $ip) {
    $this->fakeDns(['evil.example.org' => [$ip]]);

    expect(fn () => SafeHttp::inspect('https://evil.example.org'))
        ->toThrow(UnsafeUrlException::class, 'private network');
})->with([
    'loopback' => '127.0.0.1',
    'loopback range' => '127.8.8.8',
    'private 10/8' => '10.1.2.3',
    'private 172.16/12' => '172.16.0.9',
    'private 192.168/16' => '192.168.1.1',
    'link-local (cloud metadata)' => '169.254.169.254',
    'carrier-grade NAT' => '100.64.0.1',
    'this network' => '0.0.0.0',
    'multicast' => '224.0.0.1',
    'reserved' => '240.0.0.1',
    'ipv6 loopback' => '::1',
    'ipv6 unique local' => 'fd12:3456:789a::1',
    'ipv6 link-local' => 'fe80::1',
    'ipv4-mapped private' => '::ffff:10.0.0.1',
    'ipv4-mapped loopback' => '::ffff:127.0.0.1',
    'nat64' => '64:ff9b::a00:1',
]);

it('refuses a host when any one of its addresses is private', function () {
    $this->fakeDns(['rebind.example.org' => ['93.184.216.34', '10.0.0.1']]);

    expect(fn () => SafeHttp::inspect('https://rebind.example.org'))->toThrow(UnsafeUrlException::class);
});

it('refuses a host that does not resolve', function () {
    $this->fakeDns(['gone.example.org' => []]);

    expect(fn () => SafeHttp::inspect('https://gone.example.org'))->toThrow(UnsafeUrlException::class, 'could not find');
});

it('follows a redirect to a public host', function () {
    $this->fakeDns();

    Http::fake([
        'https://example.org/wp-json/' => Http::response('', 301, ['Location' => 'https://www.example.org/wp-json/']),
        'https://www.example.org/wp-json/' => Http::response(['name' => 'Blog']),
    ]);

    expect(SafeHttp::get('https://example.org/wp-json/')->json('name'))->toBe('Blog');
});

it('does not follow a redirect into a private network', function () {
    $this->fakeDns(['internal.example.org' => ['10.0.0.7']]);

    Http::fake([
        'https://example.org/*' => Http::response('', 302, ['Location' => 'https://internal.example.org/admin']),
        '*' => Http::response('secret'),
    ]);

    expect(fn () => SafeHttp::get('https://example.org/wp-json/'))->toThrow(UnsafeUrlException::class);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'internal.example.org'));
});

it('does not follow a redirect to plain http or to an ip address', function (string $location) {
    $this->fakeDns();

    Http::fake(['https://example.org/*' => Http::response('', 302, ['Location' => $location])]);

    expect(fn () => SafeHttp::get('https://example.org/'))->toThrow(UnsafeUrlException::class);
})->with(['http://example.org/', 'https://169.254.169.254/latest/meta-data/', 'https://127.0.0.1/']);

it('gives up after three redirects', function () {
    $this->fakeDns();

    Http::fake(['*' => Http::response('', 302, ['Location' => '/again'])]);

    expect(fn () => SafeHttp::get('https://example.org/'))->toThrow(UnsafeUrlException::class, 'too many times');

    Http::assertSentCount(4);
});
