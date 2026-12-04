<?php

namespace App\Blog;

use Illuminate\Support\Str;

/**
 * Markdown of a blog post to HTML that is safe to print: raw HTML in the
 * source is dropped, and links with `javascript:` and the like are not
 * made. Headings, lists, tables, code, quotes and images stay.
 */
final class BlogMarkdown
{
    public static function toHtml(string $markdown): string
    {
        $html = Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 20,
        ]);

        // Links out of the site open as nofollow, in a new tab.
        return (string) preg_replace_callback('/<a href="([^"]*)"/', function (array $match): string {
            $href = $match[1];
            $host = parse_url(html_entity_decode($href), PHP_URL_HOST);
            $own = parse_url((string) config('app.url'), PHP_URL_HOST);

            if (is_string($host) && $host !== '' && $host !== $own) {
                return '<a href="'.$href.'" rel="noopener nofollow" target="_blank"';
            }

            return $match[0];
        }, $html);
    }
}
