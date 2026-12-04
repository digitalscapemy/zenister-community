<?php

use App\Actions\Media\ImportMediaFromUrl;
use App\Enums\TeamRole;
use App\Exceptions\MediaProblem;
use App\Flows\Feeds\FeedProblem;
use App\Flows\Feeds\FeedReader;
use App\Mcp\Support\MediaImporter;
use App\Mcp\Support\ToolError;
use App\Models\Team;
use App\Models\User;
use App\Support\ResponseTooLarge;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
| Requests to addresses that users name. Every one of them must stay on
| curl with the addresses SafeHttp checked (a streamed request does not),
| and none may read a response without a size limit.
*/

beforeEach(function () {
    Storage::fake('media');
    SafeHttp::resolveUsing(fn (string $host) => ['93.184.216.34']);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function ssrfWorkspace(): array
{
    $user = User::factory()->create();
    $team = Team::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);

    return [$team, $user];
}

/**
 * Fake every request with a 404 and hand back the Guzzle options each one was sent with.
 */
function recordOutboundOptions(): ArrayObject
{
    $seen = new ArrayObject;

    Http::fake(function ($request, array $options) use ($seen) {
        $seen[] = $options;

        return Http::response('', 404);
    });

    return $seen;
}

it('stops a response that is larger than the limit while it downloads', function () {
    $progress = SafeHttp::pending('https://blog.example.org/')->getOptions()['progress'];

    $progress(0, SafeHttp::MAX_BYTES, 0, 0);

    expect(fn () => $progress(0, SafeHttp::MAX_BYTES + 1, 0, 0))->toThrow(ResponseTooLarge::class)
        ->and(fn () => $progress(SafeHttp::MAX_BYTES + 1, 0, 0, 0))->toThrow(ResponseTooLarge::class);

    $small = SafeHttp::pending('https://blog.example.org/', 1000)->getOptions()['progress'];

    $small(1000, 1000, 0, 0);

    expect(fn () => $small(0, 1001, 0, 0))->toThrow(ResponseTooLarge::class);
});

it('reports a cut-off response as a connection failure that says why', function () {
    Http::fake(fn () => throw new ResponseTooLarge('too large'));

    try {
        SafeHttp::pending('https://blog.example.org/')->get('https://blog.example.org/');
        $this->fail('The request should have failed.');
    } catch (ConnectionException $e) {
        expect(SafeHttp::tooLarge($e))->toBeTrue();
    }

    expect(SafeHttp::tooLarge(new ConnectionException('timed out')))->toBeFalse();
});

it('judges an IPv4 address written as IPv6 by the IPv4 address it is', function (string $ip) {
    SafeHttp::resolveUsing(fn (string $host) => [$ip]);

    expect(fn () => SafeHttp::inspect('https://evil.example.org'))->toThrow(UnsafeUrlException::class, 'private network');
})->with([
    'mapped, hexadecimal, private' => '::ffff:a00:1',
    'mapped, hexadecimal, loopback' => '::ffff:7f00:1',
    'mapped, hexadecimal, cloud metadata' => '::ffff:a9fe:a9fe',
    'compatible, private' => '::10.0.0.1',
    'compatible, hexadecimal, loopback' => '::7f00:1',
]);

it('still accepts a public IPv6 address and a public IPv4 address written as IPv6', function () {
    SafeHttp::resolveUsing(fn (string $host) => ['2606:2800:220:1:248:1893:25c8:1946', '::ffff:5db8:d822']);

    expect(SafeHttp::inspect('https://blog.example.org')['host'])->toBe('blog.example.org');
});

it('imports media by link over the pinned connection, never as a stream', function () {
    [$team, $user] = ssrfWorkspace();
    $seen = recordOutboundOptions();

    expect(fn () => app(ImportMediaFromUrl::class)->handle($team, $user, 'https://cdn.example.org/a.jpg'))->toThrow(MediaProblem::class);

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['stream'] ?? false)->toBeFalse()
        ->and($seen[0]['curl'][CURLOPT_RESOLVE])->toBe(['cdn.example.org:443:93.184.216.34'])
        ->and($seen[0]['allow_redirects'])->toBeFalse();

    // The download is cut off at the import limit, not at SafeHttp's default.
    $max = (int) config('media.url_import.max_bytes');
    $seen[0]['progress'](0, $max, 0, 0);

    expect(fn () => $seen[0]['progress'](0, $max + 1, 0, 0))->toThrow(ResponseTooLarge::class);
});

it('says the file is too large when an import by link is cut off', function () {
    [$team, $user] = ssrfWorkspace();

    Http::fake(fn () => throw new ResponseTooLarge('too large'));

    expect(fn () => app(ImportMediaFromUrl::class)->handle($team, $user, 'https://cdn.example.org/a.mp4'))
        ->toThrow(MediaProblem::class, 'too large');
});

it('imports media for MCP over the pinned connection, never as a stream', function () {
    [$team, $user] = ssrfWorkspace();
    config(['mcp.import_max_bytes' => 5000]);
    $seen = recordOutboundOptions();

    expect(fn () => app(MediaImporter::class)->import($team, $user, 'https://cdn.example.org/a.jpg'))->toThrow(ToolError::class);

    expect($seen)->toHaveCount(1)
        ->and($seen[0]['stream'] ?? false)->toBeFalse()
        ->and($seen[0]['curl'][CURLOPT_RESOLVE])->toBe(['cdn.example.org:443:93.184.216.34']);

    $seen[0]['progress'](0, 5000, 0, 0);

    expect(fn () => $seen[0]['progress'](0, 5001, 0, 0))->toThrow(ResponseTooLarge::class);

    Http::fake(fn () => throw new ResponseTooLarge('too large'));

    try {
        app(MediaImporter::class)->import($team, $user, 'https://cdn.example.org/b.jpg');
        $this->fail('The import should have failed.');
    } catch (ToolError $e) {
        expect($e->getMessage())->toContain('larger than an import allows');
    }
});

it('stops reading a feed at the size limit instead of holding all of it in memory', function () {
    config(['flows.sources.max_bytes' => 2000]);
    $seen = recordOutboundOptions();

    expect(fn () => app(FeedReader::class)->read('https://blog.example.org/feed.xml'))->toThrow(FeedProblem::class);

    // One byte over the limit may arrive (the reader refuses it); nothing beyond that.
    $seen[0]['progress'](0, 2001, 0, 0);

    expect(fn () => $seen[0]['progress'](0, 2002, 0, 0))->toThrow(ResponseTooLarge::class);

    Http::fake(fn () => throw new ResponseTooLarge('too large'));

    expect(fn () => app(FeedReader::class)->read('https://blog.example.org/feed.xml'))
        ->toThrow(FeedProblem::class, 'too large');
});
