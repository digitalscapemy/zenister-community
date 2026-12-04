<?php

namespace App\Connectors\Manifest;

use Normalizer;

/**
 * Text length the way X counts it (the "weighted" count of twitter-text,
 * configuration v3):
 *
 *   - the text is NFC-normalised first;
 *   - every URL counts as 23, whatever its real length (X wraps them in t.co);
 *   - an emoji, however many code points it is made of, counts as 2;
 *   - code points in U+0000-U+10FF, U+2000-U+200D, U+2010-U+201F and
 *     U+2032-U+2037 count as 1, every other code point (CJK, ...) as 2.
 *
 * Kept in step with `resources/js/lib/weighted-text.ts`, which the composer
 * uses for its live counter.
 *
 * Not a full port of twitter-text: addresses without a protocol are found
 * by a short list of common top-level domains plus any two-letter country
 * code, not by the full registry, and emoji are found by Unicode properties
 * rather than X's own emoji list. Both differ only in rare texts.
 */
final class WeightedText
{
    public const URL_LENGTH = 23;

    private const PATH = '[a-z0-9\p{Cyrillic}\x{00C0}-\x{024F}!*\'();:=+,.$\/%#\[\]\-\x{2013}_\~@|&?]*';

    private const GENERIC_TLDS = 'com|net|org|edu|gov|mil|int|info|biz|name|pro|mobi|app|dev|xyz|online|site|store|tech|blog|news|shop|club|live|cloud|design|art|page|link|media|studio|agency|digital|world|today|life|email|space|website|fun|top|icu|vip|work|one|global|group|network|academy|social';

    public static function length(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $normalised = Normalizer::normalize($text, Normalizer::FORM_C);
        $text = is_string($normalised) ? $normalised : $text;

        $weight = 0;
        $offset = 0;

        foreach (self::urls($text) as [$start, $length]) {
            $weight += self::plain(substr($text, $offset, $start - $offset)) + self::URL_LENGTH * 100;
            $offset = $start + $length;
        }

        return intdiv($weight + self::plain(substr($text, $offset)), 100);
    }

    /**
     * The URLs in a text, as [byte offset, byte length], in order.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function urls(string $text): array
    {
        $pattern = '~'
            // With a protocol: anything that looks like a host.
            .'(?<full>https?://[a-z0-9\-._\~%]+(?::\d+)?(?:[/?#]'.self::PATH.')?)'
            // Without one: only a known kind of domain, and not inside a word, a mention or an address.
            .'|(?<![a-z0-9@＠$#＃_.\-/])(?<bare>(?<labels>(?:[a-z0-9][a-z0-9\-]*\.)+)(?:(?<generic>'.self::GENERIC_TLDS.')|(?<country>[a-z]{2}))(?![a-z0-9\-])(?::\d+)?(?<path>[/?#]'.self::PATH.')?)'
            .'~iu';

        if (! preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            return [];
        }

        $urls = [];

        foreach ($matches as $match) {
            [$url, $start] = $match[0];

            if (($match['bare'][0] ?? null) !== null) {
                $short = substr_count((string) $match['labels'][0], '.') === 1
                    && ($match['country'][0] ?? null) !== null
                    && ($match['path'][0] ?? null) === null;

                // "name.cc" alone is not linked by X (too many false hits), except its own t.co.
                if ($short && strtolower($url) !== 't.co') {
                    continue;
                }
            }

            $url = self::withoutTrailingPunctuation($url);

            if ($url !== '') {
                $urls[] = [$start, strlen($url)];
            }
        }

        return $urls;
    }

    /**
     * A sentence's punctuation right after a URL is not part of it.
     */
    private static function withoutTrailingPunctuation(string $url): string
    {
        $trimmed = rtrim($url, '.,;:!?\'');

        while (str_ends_with($trimmed, ')') && substr_count($trimmed, '(') < substr_count($trimmed, ')')) {
            $trimmed = rtrim(substr($trimmed, 0, -1), '.,;:!?\'');
        }

        return $trimmed;
    }

    /**
     * The weight (in hundredths) of text that holds no URL.
     */
    private static function plain(string $text): int
    {
        if ($text === '' || ! preg_match_all('/\X/u', $text, $clusters)) {
            return 0;
        }

        $weight = 0;

        foreach ($clusters[0] as $cluster) {
            if (strlen($cluster) === 1) {
                $weight += 100;

                continue;
            }

            if (self::isEmoji($cluster)) {
                $weight += 200;

                continue;
            }

            foreach (mb_str_split($cluster) as $character) {
                $code = mb_ord($character);

                $weight += ($code <= 4351 || ($code >= 8192 && $code <= 8205) || ($code >= 8208 && $code <= 8223) || ($code >= 8242 && $code <= 8247)) ? 100 : 200;
            }
        }

        return $weight;
    }

    /**
     * One grapheme cluster that X shows as an emoji: a pictograph with emoji
     * presentation (by default or through U+FE0F), a keycap, or a flag.
     */
    private static function isEmoji(string $cluster): bool
    {
        return preg_match('/\p{Emoji_Presentation}|\p{Extended_Pictographic}\x{FE0F}|\x{20E3}|\p{Regional_Indicator}{2}/u', $cluster) === 1;
    }
}
