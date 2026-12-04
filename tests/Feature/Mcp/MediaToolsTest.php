<?php

use App\Enums\MediaStatus;
use App\Enums\TeamRole;
use App\Mcp\Tools\CreatePost;
use App\Mcp\Tools\GetMedia;
use App\Mcp\Tools\ImportMediaFromUrl;
use App\Mcp\Tools\ListMedia;
use App\Models\Media;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mcp\Support\UsesMcp;
use Tests\Feature\Media\UploadsMedia;

uses(UsesMcp::class, UploadsMedia::class);

beforeEach(function () {
    Storage::fake('media');
    $this->fakeDns();

    [$this->user, $this->team] = $this->mcpWorkspace();
    $this->fakePlatform();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);

    $this->actingThroughMcp($this->user, $this->team);
});

it('imports a file from a public address into the library', function () {
    $bytes = $this->jpeg(800, 600);

    Http::fake(['https://cdn.example.org/*' => Http::response($bytes, 200, ['Content-Type' => 'image/jpeg'])]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/launch/poster.jpg', 'alt_text' => 'The launch poster'])
        ->assertOk()
        ->assertSee('Imported poster.jpg')
        ->assertStructuredContentPaths([
            'status' => 'ready',
            'kind' => 'image',
            'filename' => 'poster.jpg',
            'content_type' => 'image/jpeg',
            'size_bytes' => strlen($bytes),
            'width' => 800,
            'height' => 600,
            'alt_text' => 'The launch poster',
        ])
        ->assertStructuredContentMissingPath('url');

    $media = Media::query()->sole();

    expect($media->team_id)->toBe($this->team->id)
        ->and($media->uploaded_by)->toBe($this->user->id)
        ->and($media->origin)->toBe('url_import')
        ->and($media->status)->toBe(MediaStatus::Ready)
        ->and(Storage::disk('media')->exists($media->storage_key))->toBeTrue();

    Http::assertSentCount(1);

    // The imported file can go straight into a post.
    $this->tool(CreatePost::class, ['text' => 'With the poster', 'media_ids' => [$media->id], 'channels' => [$this->channel->id]])
        ->assertOk()
        ->assertStructuredContentPath('media_ids', [$media->id]);
});

it('reads the real type from the bytes, not from what the address claims', function () {
    Http::fake(['*' => Http::response('<html><body>An image is shown here</body></html>', 200, ['Content-Type' => 'image/jpeg'])]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/page.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'unsupported_media_type');

    expect(Media::query()->count())->toBe(0);
});

it('refuses addresses that are not public https, without calling them', function (string $url) {
    Http::fake();
    $this->fakeDns(['intranet.example.org' => ['10.0.0.5']]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => $url])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'unsafe_url');

    Http::assertNothingSent();
    expect(Media::query()->count())->toBe(0);
})->with([
    'http://cdn.example.org/poster.jpg',
    'https://127.0.0.1/poster.jpg',
    'https://intranet.example.org/poster.jpg',
    'file:///etc/passwd',
]);

it('does not follow a redirect to a private address', function () {
    $this->fakeDns(['metadata.example.org' => ['169.254.169.254']]);

    Http::fake(['https://cdn.example.org/*' => Http::response('', 302, ['Location' => 'https://metadata.example.org/latest'])]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/poster.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'unsafe_url');

    Http::assertSentCount(1);
});

it('refuses a file that is too large or cannot be fetched', function () {
    config(['mcp.import_max_bytes' => 1000]);

    Http::fake([
        'https://cdn.example.org/big.jpg' => Http::response($this->jpeg(800, 600), 200),
        'https://cdn.example.org/gone.jpg' => Http::response('Not found', 404),
    ]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/big.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPaths(['code' => 'payload_too_large', 'max_bytes' => 1000]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/gone.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'import_failed');

    expect(Media::query()->count())->toBe(0);
});

it('needs a role that may upload, and the plan\'s storage', function () {
    Http::fake(['*' => Http::response($this->jpeg(), 200)]);

    $this->actingThroughMcp($this->member($this->team, TeamRole::Viewer), $this->team);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/poster.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPath('code', 'role_forbidden');

    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, 'media.storage_gb' => ['value' => 0]]])->save();
    $this->actingThroughMcp($this->user, $this->team);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/poster.jpg'])
        ->assertHasErrors()
        ->assertStructuredContentPaths(['code' => 'plan_limit_reached', 'limit' => 'media_storage_bytes']);

    expect(Media::query()->count())->toBe(0);
});

it('lists the library and shows one file, inside the workspace only', function () {
    Http::fake([
        'https://cdn.example.org/a.jpg' => Http::response($this->jpeg(), 200),
        'https://cdn.example.org/b.png' => Http::response($this->png(), 200),
    ]);

    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/a.jpg', 'filename' => 'Autumn menu.jpg'])->assertOk();
    $this->travel(1)->minutes();
    $this->tool(ImportMediaFromUrl::class, ['source_url' => 'https://cdn.example.org/b.png'])->assertOk();

    [$first, $second] = Media::query()->orderBy('created_at')->get()->all();

    $this->tool(ListMedia::class)
        ->assertOk()
        ->assertSee('2 file(s).')
        ->assertStructuredContentCount(2, 'data')
        ->assertStructuredContentPaths([
            'data.0.id' => $second->id,
            'data.0.content_type' => 'image/png',
            'data.1.id' => $first->id,
            'data.1.filename' => 'Autumn menu.jpg',
            'data.1.status' => 'ready',
            'next_cursor' => null,
        ]);

    $this->tool(ListMedia::class, ['q' => 'autumn'])->assertStructuredContentCount(1, 'data')->assertStructuredContentPath('data.0.id', $first->id);
    $this->tool(ListMedia::class, ['limit' => 1])->assertSee('more with next_cursor')->assertStructuredContentCount(1, 'data');

    $this->tool(GetMedia::class, ['media_id' => $first->id])
        ->assertOk()
        ->assertSee('is ready to use')
        ->assertStructuredContentPaths(['id' => $first->id, 'status' => 'ready', 'kind' => 'image']);

    // Another workspace sees none of it.
    [$stranger, $theirs] = $this->mcpWorkspace();
    $this->actingThroughMcp($stranger, $theirs);

    $this->tool(ListMedia::class)->assertOk()->assertStructuredContentCount(0, 'data');
    $this->tool(GetMedia::class, ['media_id' => $first->id])->assertHasErrors()->assertStructuredContentPath('code', 'not_found');
});
