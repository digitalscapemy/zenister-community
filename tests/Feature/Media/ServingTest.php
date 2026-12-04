<?php

use App\Media\MediaStorage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

beforeEach(function () {
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->actingAs($this->user);

    $this->bytes = $this->jpeg();
    $this->media = $this->uploaded($this->team, $this->bytes);
});

it('serves a file through its signed address, to anyone who holds it', function () {
    $url = $this->media->temporaryUrl();

    // A platform pulling the file has no session.
    auth()->logout();

    $response = $this->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

    expect(file_get_contents($response->baseResponse->getFile()->getPathname()))->toBe($this->bytes);
});

it('stops serving when the signed address has expired', function () {
    $url = $this->media->temporaryUrl();
    $short = $this->media->temporaryUrl(now()->addMinutes(2));

    $this->travel(3)->minutes();

    $this->get($short)->assertForbidden();
    $this->get($url)->assertOk();

    // The default lifetime is 30 minutes.
    $this->travel(28)->minutes();

    $this->get($url)->assertForbidden();
});

it('refuses an address without a signature, or with a changed one', function () {
    $url = $this->media->temporaryUrl();
    $path = parse_url($url, PHP_URL_PATH);

    $this->get($path)->assertForbidden();
    $this->get($url.'0')->assertForbidden();

    // The signature covers the path: it cannot be reused for another file.
    $other = $this->uploaded($this->team, $this->png(), 'b.png', 'image/png');

    $this->get(str_replace($this->media->storage_key, $other->storage_key, $url))->assertForbidden();
});

it('serves the thumbnail the same way', function () {
    $this->get($this->media->thumbnailUrl())->assertOk()->assertHeader('Content-Type', 'image/webp');
});

it('never serves the parts of an open upload, or a path outside the disk', function () {
    Storage::disk('media')->put('.uploads/abc/1', 'part');

    $signed = fn (string $path) => URL::temporarySignedRoute('media.file', now()->addMinute(), ['path' => $path]);

    $this->get($signed('.uploads/abc/1'))->assertNotFound();
    $this->get($signed('../../.env'))->assertNotFound();
    $this->get($signed('w1/missing.jpg'))->assertNotFound();
});

it('keeps the disk private', function () {
    expect(config('filesystems.disks.media.visibility'))->toBe('private')
        ->and(config('filesystems.disks.media.serve'))->toBeFalse()
        ->and(app(MediaStorage::class)->isRemote())->toBeFalse();
});
