<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * HTTP to hosts that users name (a Mastodon server, a WordPress site, a
 * Bluesky PDS). Guards against server-side request forgery:
 *
 * - https only, default port only, no credentials in the URL, no IP literals;
 * - the host is resolved and refused when ANY address is private, loopback,
 *   link-local or otherwise not publicly routable;
 * - the connection is pinned to the addresses that were checked, so a
 *   second DNS answer cannot point it somewhere else;
 * - redirects are never followed blindly: `pending()` does not follow them
 *   at all, `get()` re-checks every hop;
 * - short timeouts, and a response larger than the caller allows is cut off
 *   while it downloads (`MAX_BYTES` unless the caller says otherwise).
 *
 * Do not add the `stream` request option to a request made here: Guzzle
 * then uses PHP's stream wrapper instead of curl, which ignores the pinned
 * addresses and the size limit.
 *
 * See docs/ARCHITECTURE.md section 10.2.
 */
final class SafeHttp
{
    public const TIMEOUT = 15;

    public const CONNECT_TIMEOUT = 5;

    public const MAX_REDIRECTS = 3;

    /** Bytes of a response that are read when the caller names no limit of its own. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    /**
     * Replace DNS (tests). The closure gets a host and returns its addresses.
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * A request builder for `$url`'s host: checked, pinned, no redirects.
     * Use it for the one URL it was made for.
     *
     * A response larger than `$maxBytes` is cut off and the request fails
     * with a ConnectionException for which `tooLarge()` is true.
     *
     * @throws UnsafeUrlException
     */
    public static function pending(string $url, ?int $maxBytes = null): PendingRequest
    {
        $target = self::inspect($url);

        $addresses = array_map(
            fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            $target['ips'],
        );

        return Http::timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->withoutRedirecting()
            ->withUserAgent('Zenister/1.0 (+https://zenister.ai)')
            ->withOptions([
                'curl' => [
                    CURLOPT_RESOLVE => ["{$target['host']}:443:".implode(',', $addresses)],
                ],
                'progress' => self::limit(max(1, $maxBytes ?? self::MAX_BYTES)),
            ])
            ->withMiddleware(self::reportTooLarge(...));
    }

    /**
     * Whether a failed request was one SafeHttp cut off for its size.
     */
    public static function tooLarge(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ResponseTooLarge) {
                return true;
            }
        }

        return false;
    }

    /**
     * The transfer's progress callback: stops the download as soon as the
     * announced or the received size passes the limit.
     *
     * @return Closure(int, int, int=, int=): void
     */
    private static function limit(int $maxBytes): Closure
    {
        return static function (int $downloadTotal, int $downloaded, int $uploadTotal = 0, int $uploaded = 0) use ($maxBytes): void {
            if ($downloadTotal > $maxBytes || $downloaded > $maxBytes) {
                throw new ResponseTooLarge('The answer was larger than Zenister reads.');
            }
        };
    }

    /**
     * Guzzle middleware: a transfer stopped for its size ends as a plain
     * connection failure, whatever status line had already arrived, so
     * callers have one exception to catch.
     */
    private static function reportTooLarge(callable $handler): Closure
    {
        return static function (RequestInterface $request, array $options) use ($handler) {
            $fail = static function (mixed $reason) use ($request) {
                if ($reason instanceof Throwable && self::tooLarge($reason)) {
                    throw new ConnectException('The answer was larger than Zenister reads.', $request, $reason);
                }

                return Create::rejectionFor($reason);
            };

            try {
                return $handler($request, $options)->then(null, $fail);
            } catch (ResponseTooLarge $e) {
                return Create::rejectionFor(new ConnectException('The answer was larger than Zenister reads.', $request, $e));
            }
        };
    }

    /**
     * GET without credentials, following up to three redirects and checking
     * each hop the same way. Never send secrets through this: use
     * `pending()` for authenticated calls, so a redirect cannot carry them
     * to another host.
     *
     * @param  array<string, mixed>  $query
     *
     * @throws UnsafeUrlException
     * @throws ConnectionException
     */
    public static function get(string $url, array $query = []): Response
    {
        if ($query !== []) {
            // Appended by hand: a `query` option would replace a query the URL already has.
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query);
        }

        $response = self::pending($url)->acceptJson()->get($url);

        for ($hop = 0; $hop < self::MAX_REDIRECTS && $response->redirect(); $hop++) {
            $location = $response->header('Location');

            if ($location === '') {
                break;
            }

            $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));
            $response = self::pending($url)->acceptJson()->get($url);
        }

        if ($response->redirect()) {
            throw new UnsafeUrlException('That address redirects too many times.');
        }

        return $response;
    }

    /**
     * Check a URL without calling it.
     *
     * @return array{host: string, ips: list<string>}
     *
     * @throws UnsafeUrlException
     */
    public static function inspect(string $url): array
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeUrlException('Enter a full address, like https://example.com.');
        }

        if (strtolower($parts['scheme']) !== 'https') {
            throw new UnsafeUrlException('The address must start with https://.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('The address must not contain a username or password.');
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            throw new UnsafeUrlException('The address must use the standard HTTPS port.');
        }

        $host = strtolower(rtrim($parts['host'], '.'));

        if (
            filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || ! str_contains($host, '.')
            || ! preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $host)
            || preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|test|invalid|example)$/', $host)
        ) {
            throw new UnsafeUrlException('Enter a public domain name, like example.com.');
        }

        $ips = self::resolve($host);

        if ($ips === []) {
            throw new UnsafeUrlException("We could not find {$host}. Check the address.");
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                throw new UnsafeUrlException("{$host} points to a private network, so Zenister will not connect to it.");
            }
        }

        return ['host' => $host, 'ips' => $ips];
    }

    /**
     * Whether an address is publicly routable.
     */
    public static function isPublicIp(string $ip): bool
    {
        // IPv4 written as IPv6 is judged as the IPv4 it is, however it is
        // spelled: ::ffff:10.0.0.1, ::ffff:a00:1 or the old ::10.0.0.1.
        $mapped = str_contains($ip, ':') ? @inet_pton($ip) : false;

        if (
            is_string($mapped) && strlen($mapped) === 16
            && ! in_array($mapped, [inet_pton('::'), inet_pton('::1')], true)
            && (str_starts_with($mapped, str_repeat("\0", 10)."\xff\xff") || str_starts_with($mapped, str_repeat("\0", 12)))
        ) {
            $ip = (string) inet_ntop(substr($mapped, 12));
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            // Ranges the filter flags do not cover: carrier-grade NAT, IETF
            // protocol assignments, benchmarking, multicast and above.
            foreach ([['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 3]] as [$network, $bits]) {
                $mask = -1 << (32 - $bits);

                if (($long & $mask) === (ip2long($network) & $mask)) {
                    return false;
                }
            }

            return true;
        }

        $packed = inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);

        return ! (
            $first === 0xFF                                  // multicast ff00::/8
            || ($first & 0xFE) === 0xFC                      // unique local fc00::/7
            || ($first === 0xFE && ($second & 0xC0) === 0x80) // link-local fe80::/10
            || $packed === inet_pton('::1')
            || $packed === inet_pton('::')
            || str_starts_with($packed, "\x00\x64\xff\x9b")   // NAT64 64:ff9b::/32
            || str_starts_with($packed, "\x20\x02")           // 6to4 2002::/16 (embeds IPv4)
        );
    }

    /**
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }

        $ips = [];

        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        if ($ips === []) {
            $ips = gethostbynamel($host) ?: [];
        }

        return array_values(array_unique($ips));
    }
}
