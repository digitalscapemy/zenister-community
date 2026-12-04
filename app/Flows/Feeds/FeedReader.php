<?php

namespace App\Flows\Feeds;

use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;

/**
 * Fetches a feed from an address a member typed. Always through SafeHttp:
 * https only, never a private or loopback address, the connection pinned
 * to the addresses that were checked, and every redirect checked the same
 * way before it is followed. No credentials are ever sent.
 *
 * Sends `If-None-Match` / `If-Modified-Since` when it has them, so a feed
 * that did not change costs the publisher almost nothing.
 */
class FeedReader
{
    public const ACCEPT = 'application/rss+xml, application/atom+xml, application/rdf+xml, application/xml;q=0.9, text/xml;q=0.8, */*;q=0.1';

    public function __construct(private FeedParser $parser) {}

    /**
     * @return array{modified: bool, etag: string|null, last_modified: string|null, feed: array{title: string|null, site_url: string|null, items: list<array<string, mixed>>}|null}
     *
     * @throws FeedProblem
     */
    public function read(string $url, ?string $etag = null, ?string $lastModified = null): array
    {
        $headers = array_filter([
            'Accept' => self::ACCEPT,
            'If-None-Match' => $etag,
            'If-Modified-Since' => $lastModified,
        ]);

        // One byte over the limit still arrives, so the check below can tell "too large" from "just fits".
        $max = (int) config('flows.sources.max_bytes');

        try {
            $response = SafeHttp::pending($url, $max + 1)->withHeaders($headers)->get($url);

            for ($hop = 0; $hop < SafeHttp::MAX_REDIRECTS && $response->redirect(); $hop++) {
                $location = $response->header('Location');

                if ($location === '') {
                    break;
                }

                $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));
                $response = SafeHttp::pending($url, $max + 1)->withHeaders($headers)->get($url);
            }
        } catch (UnsafeUrlException $e) {
            throw new FeedProblem($e->getMessage());
        } catch (ConnectionException $e) {
            if (SafeHttp::tooLarge($e)) {
                throw new FeedProblem('That feed is too large to read.');
            }

            throw new FeedProblem('The feed could not be reached. Check the address.');
        }

        if ($response->status() === 304) {
            return ['modified' => false, 'etag' => $etag, 'last_modified' => $lastModified, 'feed' => null];
        }

        if ($response->redirect()) {
            throw new FeedProblem('That address redirects too many times.');
        }

        if (! $response->successful()) {
            throw new FeedProblem("The feed answered with an error ({$response->status()}).");
        }

        $body = $response->body();

        if (strlen($body) > $max) {
            throw new FeedProblem('That feed is too large to read.');
        }

        return [
            'modified' => true,
            'etag' => $response->header('ETag') ?: null,
            'last_modified' => $response->header('Last-Modified') ?: null,
            'feed' => $this->parser->parse($body, $url),
        ];
    }
}
