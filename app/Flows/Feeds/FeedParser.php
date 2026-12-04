<?php

namespace App\Flows\Feeds;

use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMNode;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads RSS 2.0, RSS 1.0 (RDF) and Atom into one plain shape, with PHP's
 * own XML extension.
 *
 * A feed is text from a stranger, so it is parsed defensively: a document
 * that declares entities is refused outright (entity expansion, external
 * entities), the parser never touches the network (`LIBXML_NONET`), no DTD
 * is loaded and no entity is substituted. HTML inside an item is reduced
 * to text.
 *
 * @phpstan-type FeedItem array{guid: string, url: string|null, title: string|null, summary: string|null, author: string|null, image_url: string|null, published_at: CarbonImmutable|null}
 * @phpstan-type Feed array{title: string|null, site_url: string|null, items: list<FeedItem>}
 */
final class FeedParser
{
    public const MAX_ITEMS = 50;

    public const MAX_SUMMARY = 1000;

    /**
     * @return Feed
     *
     * @throws FeedProblem
     */
    public function parse(string $xml, string $feedUrl): array
    {
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");

        if ($xml === '' || stripos($xml, '<!ENTITY') !== false) {
            throw new FeedProblem('That address does not hold an RSS or Atom feed.');
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // The text check above only sees a document in an ASCII-compatible encoding. This one
        // sees what the parser saw, so a UTF-16 feed cannot bring entities in past it.
        if ($loaded && $document->doctype !== null && $document->doctype->entities->length > 0) {
            throw new FeedProblem('That address does not hold an RSS or Atom feed.');
        }

        $root = $loaded ? $document->documentElement : null;

        if ($root === null) {
            throw new FeedProblem('That address does not hold an RSS or Atom feed.');
        }

        return match (Str::lower($root->localName ?? '')) {
            'rss' => $this->rss(self::child($root, 'channel') ?? $root, null, $feedUrl),
            'rdf' => $this->rss(self::child($root, 'channel') ?? $root, $root, $feedUrl),
            'feed' => $this->atom($root, $feedUrl),
            default => throw new FeedProblem('That address does not hold an RSS or Atom feed.'),
        };
    }

    /**
     * @param  DOMElement|null  $itemsIn  Where the items are when not inside the channel (RSS 1.0).
     * @return Feed
     */
    private function rss(DOMElement $channel, ?DOMElement $itemsIn, string $feedUrl): array
    {
        $items = [];

        foreach (self::children($itemsIn ?? $channel, 'item') as $item) {
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }

            $link = self::absolute(self::text($item, 'link'), $feedUrl);
            $guid = self::text($item, 'guid') ?? $link;
            $html = self::text($item, 'encoded') ?? self::text($item, 'description');

            if ($guid === null) {
                continue;
            }

            $items[] = [
                'guid' => $guid,
                'url' => $link,
                'title' => self::plain(self::text($item, 'title'), 500),
                'summary' => self::plain(self::text($item, 'description') ?? $html, self::MAX_SUMMARY),
                'author' => self::plain(self::text($item, 'creator') ?? self::text($item, 'author'), 200),
                'image_url' => self::image($item, $html, $feedUrl),
                'published_at' => self::date(self::text($item, 'pubDate') ?? self::text($item, 'date')),
            ];
        }

        return [
            'title' => self::plain(self::text($channel, 'title'), 200),
            'site_url' => self::absolute(self::text($channel, 'link'), $feedUrl),
            'items' => $items,
        ];
    }

    /**
     * @return Feed
     */
    private function atom(DOMElement $feed, string $feedUrl): array
    {
        $items = [];

        foreach (self::children($feed, 'entry') as $entry) {
            if (count($items) >= self::MAX_ITEMS) {
                break;
            }

            $link = self::absolute(self::atomLink($entry), $feedUrl);
            $guid = self::text($entry, 'id') ?? $link;
            $html = self::text($entry, 'content') ?? self::text($entry, 'summary');
            $author = self::child($entry, 'author');

            if ($guid === null) {
                continue;
            }

            $items[] = [
                'guid' => $guid,
                'url' => $link,
                'title' => self::plain(self::text($entry, 'title'), 500),
                'summary' => self::plain(self::text($entry, 'summary') ?? $html, self::MAX_SUMMARY),
                'author' => self::plain($author === null ? null : self::text($author, 'name'), 200),
                'image_url' => self::image($entry, $html, $feedUrl),
                'published_at' => self::date(self::text($entry, 'published') ?? self::text($entry, 'updated')),
            ];
        }

        return [
            'title' => self::plain(self::text($feed, 'title'), 200),
            'site_url' => self::absolute(self::atomLink($feed), $feedUrl),
            'items' => $items,
        ];
    }

    /**
     * The address of an Atom entry or feed: its `alternate` link, else its first link that is not the feed itself.
     */
    private static function atomLink(DOMElement $node): ?string
    {
        $fallback = null;

        foreach (self::children($node, 'link') as $link) {
            $rel = $link->getAttribute('rel');
            $href = trim($link->getAttribute('href'));

            if ($href === '') {
                continue;
            }

            if ($rel === 'alternate') {
                return $href;
            }

            if ($rel === '') {
                $fallback ??= $href;
            }
        }

        return $fallback;
    }

    /**
     * An item's picture: an image enclosure, a media element, else the
     * first image in its HTML. Only https addresses are kept.
     */
    private static function image(DOMElement $item, ?string $html, string $feedUrl): ?string
    {
        $candidates = [];

        foreach ($item->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $name = Str::lower($node->localName ?? '');
            $type = Str::lower($node->getAttribute('type'));

            if ($name === 'enclosure' && str_starts_with($type, 'image/')) {
                $candidates[] = $node->getAttribute('url');
            } elseif ($name === 'link' && $node->getAttribute('rel') === 'enclosure' && str_starts_with($type, 'image/')) {
                $candidates[] = $node->getAttribute('href');
            } elseif ($name === 'content' && $node->getAttribute('url') !== '' && ($node->getAttribute('medium') === 'image' || str_starts_with($type, 'image/') || $type === '')) {
                $candidates[] = $node->getAttribute('url');
            } elseif ($name === 'thumbnail' && $node->getAttribute('url') !== '') {
                $candidates[] = $node->getAttribute('url');
            }
        }

        if ($html !== null && preg_match('/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $match) === 1) {
            $candidates[] = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
        }

        foreach ($candidates as $candidate) {
            $url = self::absolute($candidate, $feedUrl);

            if ($url !== null && str_starts_with(Str::lower($url), 'https://')) {
                return $url;
            }
        }

        return null;
    }

    private static function child(DOMNode $node, string $name): ?DOMElement
    {
        foreach (self::children($node, $name) as $child) {
            return $child;
        }

        return null;
    }

    /**
     * Direct children with that local name, whatever their namespace prefix.
     *
     * @return list<DOMElement>
     */
    private static function children(DOMNode $node, string $name): array
    {
        $found = [];

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && Str::lower($child->localName ?? '') === Str::lower($name)) {
                $found[] = $child;
            }
        }

        return $found;
    }

    private static function text(DOMNode $node, string $name): ?string
    {
        // The first one with text: a channel can hold an empty <atom:link> next to its <link>.
        foreach (self::children($node, $name) as $child) {
            $text = trim($child->textContent);

            if ($text !== '') {
                return $text;
            }
        }

        return null;
    }

    /**
     * HTML reduced to one line of text.
     */
    private static function plain(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = html_entity_decode(strip_tags((string) preg_replace('/<(br|\/p|\/div|\/li)\b[^>]*>/i', ' ', $value)), ENT_QUOTES | ENT_HTML5);
        $text = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')));

        return $text === '' ? null : Str::limit($text, $max, '…');
    }

    private static function absolute(?string $url, string $base): ?string
    {
        $url = $url === null ? '' : trim($url);

        if ($url === '') {
            return null;
        }

        try {
            $resolved = (string) UriResolver::resolve(Utils::uriFor($base), Utils::uriFor($url));
        } catch (Throwable) {
            return null;
        }

        return preg_match('#^https?://#i', $resolved) === 1 ? Str::limit($resolved, 2000, '') : null;
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
