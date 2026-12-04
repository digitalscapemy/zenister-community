<?php

use App\Flows\Feeds\FeedParser;
use App\Flows\Feeds\FeedProblem;

/*
| A feed is XML from a stranger. A document that declares entities is
| refused whatever its encoding: entity expansion ("billion laughs") and
| external entities both start with a declaration.
*/

function feedWithEntities(string $declaration): string
{
    return <<<XML
        <?xml version="1.0" encoding="ENC"?>
        <!DOCTYPE rss [{$declaration}]>
        <rss version="2.0"><channel><title>Feed</title><link>https://blog.example.org</link>
        <item><title>&a;</title><link>https://blog.example.org/1</link><guid>1</guid></item>
        </channel></rss>
        XML;
}

it('refuses a feed that declares entities', function (string $declaration) {
    $xml = str_replace('ENC', 'UTF-8', feedWithEntities($declaration));

    expect(fn () => (new FeedParser)->parse($xml, 'https://blog.example.org/feed'))->toThrow(FeedProblem::class);
})->with([
    'internal entity' => '<!ENTITY a "expanded">',
    'nested entities' => '<!ENTITY b "bbbbbbbbbb"><!ENTITY a "&b;&b;&b;&b;&b;&b;&b;&b;&b;&b;">',
    'external entity' => '<!ENTITY a SYSTEM "file:///etc/passwd">',
]);

it('refuses a feed that declares entities in an encoding the text check cannot read', function (string $encoding) {
    $xml = mb_convert_encoding(str_replace('ENC', 'UTF-16', feedWithEntities('<!ENTITY a "expanded">')), $encoding, 'UTF-8');

    expect(fn () => (new FeedParser)->parse("\xFF\xFE".$xml, 'https://blog.example.org/feed'))->toThrow(FeedProblem::class);
})->with(['UTF-16LE']);

it('never reads a local file or the network for an external entity', function () {
    // Entities written so the text check does not see them: the parser still must not resolve them.
    $xml = mb_convert_encoding(str_replace('ENC', 'UTF-16', feedWithEntities('<!ENTITY a SYSTEM "file:///etc/hostname">')), 'UTF-16LE', 'UTF-8');

    expect(fn () => (new FeedParser)->parse("\xFF\xFE".$xml, 'https://blog.example.org/feed'))->toThrow(FeedProblem::class);
});

it('still reads an ordinary feed', function () {
    $xml = '<?xml version="1.0"?><rss version="2.0"><channel><title>Feed</title><link>https://blog.example.org</link>'
        .'<item><title>Hello &amp; welcome</title><link>https://blog.example.org/1</link><guid>1</guid></item></channel></rss>';

    $feed = (new FeedParser)->parse($xml, 'https://blog.example.org/feed');

    expect($feed['items'])->toHaveCount(1)
        ->and($feed['items'][0]['title'])->toBe('Hello & welcome');
});
