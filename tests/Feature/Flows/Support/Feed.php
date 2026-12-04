<?php

namespace Tests\Feature\Flows\Support;

/**
 * A feed as text, for the tests.
 */
final class Feed
{
    public const URL = 'https://blog.acme.io/feed.xml';

    /**
     * An RSS 2.0 document. Items: `{guid, title, link?, description?, pubDate?, image?, author?}`.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function rss(array $items, string $title = 'Acme blog'): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel>';
        $xml .= "<title>{$title}</title><link>https://blog.acme.io/</link><description>News</description>";

        foreach ($items as $item) {
            $xml .= '<item>';
            $xml .= '<guid>'.e($item['guid']).'</guid>';
            $xml .= '<title>'.e($item['title'] ?? 'Untitled').'</title>';
            $xml .= '<link>'.e($item['link'] ?? "https://blog.acme.io/{$item['guid']}").'</link>';
            $xml .= '<description><![CDATA['.($item['description'] ?? 'A summary.').']]></description>';

            if (isset($item['pubDate'])) {
                $xml .= '<pubDate>'.$item['pubDate'].'</pubDate>';
            }

            if (isset($item['author'])) {
                $xml .= '<dc:creator>'.e($item['author']).'</dc:creator>';
            }

            if (isset($item['image'])) {
                $xml .= '<enclosure url="'.e($item['image']).'" type="image/jpeg" length="1" />';
            }

            $xml .= '</item>';
        }

        return $xml.'</channel></rss>';
    }
}
