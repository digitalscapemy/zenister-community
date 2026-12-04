<?php

use App\Enums\MediaStatus;
use App\Models\Media;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

beforeEach(function () {
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->actingAs($this->user);
});

it('refuses a file type that is not on the allow-list before anything is uploaded', function (string $type) {
    $this->postJson('/app/media', [
        'filename' => 'file.bin', 'content_type' => $type, 'size_bytes' => 100,
    ])->assertStatus(422)->assertJsonValidationErrors('content_type');

    expect(Media::query()->count())->toBe(0);
})->with([
    'svg' => 'image/svg+xml',
    'html' => 'text/html',
    'executable' => 'application/x-msdownload',
    'script' => 'application/javascript',
    'zip' => 'application/zip',
    'heic' => 'image/heic',
]);

it('reads the type from the bytes and refuses what the claim was hiding', function (string $bytes, string $name, string $claimed) {
    $response = $this->upload($this->team, $bytes, $name, $claimed)->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('error.code', 'unsupported_format')
        ->assertJsonPath('url', null);

    $media = Media::query()->findOrFail($response->json('id'));

    // The file is not kept, and it does not use up storage.
    expect($media->status)->toBe(MediaStatus::Failed)
        ->and(Storage::disk('media')->exists($media->storage_key))->toBeFalse()
        ->and(Storage::disk('media')->allFiles())->toBe([])
        ->and(Media::query()->countedForStorage()->count())->toBe(0);

    // A failed upload never shows up in the library.
    $this->getJson('/app/media')->assertOk()->assertJsonCount(0, 'data');
})->with([
    // Harmless on purpose: a real web shell here gets the test's file locked by the host's antivirus.
    'php script as jpeg' => ['<?php echo "hello from php"; ?>', 'script.jpg', 'image/jpeg'],
    'svg as png' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>', 'logo.png', 'image/png'],
    'html as pdf' => ['<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', 'page.pdf', 'application/pdf'],
    'windows executable as mp4' => ["MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF\x00\x00".str_repeat("\x00", 200), 'clip.mp4', 'video/mp4'],
    'linux executable as gif' => ["\x7FELF\x02\x01\x01\x00".str_repeat("\x00", 200), 'loop.gif', 'image/gif'],
    'shell script as webp' => ["#!/bin/sh\nrm -rf /\n", 'pic.webp', 'image/webp'],
    'zip as pdf' => ["PK\x03\x04\x14\x00\x00\x00\x08\x00".str_repeat("\x00", 100), 'doc.pdf', 'application/pdf'],
    'plain text as jpeg' => ['just some words', 'note.jpg', 'image/jpeg'],
]);

it('refuses an image that cannot be decoded', function () {
    // A real JPEG header with the picture cut off.
    $this->upload($this->team, substr($this->jpeg(), 0, 12))->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('error.code', 'corrupt_file');
});

it('refuses an image with more pixels than allowed', function () {
    config(['media.max_image_pixels' => 100 * 100]);

    $this->upload($this->team, $this->jpeg(200, 100))->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('error.code', 'too_large');
});

it('caps the declared size per kind', function (string $type, int $megabytes, string $message) {
    $limit = $megabytes * 1024 * 1024;

    $this->postJson('/app/media', [
        'filename' => 'big', 'content_type' => $type, 'size_bytes' => $limit + 1,
    ])->assertStatus(422)->assertJsonValidationErrors(['size_bytes' => $message]);

    $this->postJson('/app/media', [
        'filename' => 'fits', 'content_type' => $type, 'size_bytes' => $limit,
    ])->assertCreated();
})->with([
    'image' => ['image/png', 20, 'Image files can be up to 20 MB.'],
    'gif' => ['image/gif', 20, 'GIF files can be up to 20 MB.'],
    'video' => ['video/mp4', 1024, 'Video files can be up to 1 GB.'],
    'document' => ['application/pdf', 100, 'Document files can be up to 100 MB.'],
]);

it('holds the real size against the cap of the real kind', function () {
    $bytes = $this->jpeg();

    $session = $this->postJson('/app/media', [
        // Declared as a video, which may be far larger than an image.
        'filename' => 'clip.mp4', 'content_type' => 'video/mp4', 'size_bytes' => strlen($bytes),
    ])->assertCreated();

    $parts = $this->putParts($session, $bytes);

    config(['media.kinds.image.max_bytes' => strlen($bytes) - 1]);

    $this->postJson("/app/media/{$session->json('id')}/complete", ['parts' => $parts])
        ->assertOk()
        ->assertJsonPath('status', 'failed')
        ->assertJsonPath('error.code', 'too_large');

    expect(Storage::disk('media')->allFiles())->toBe([]);
});

it('does not take more bytes than the upload declared', function () {
    $bytes = $this->jpeg();

    $session = $this->postJson('/app/media', [
        'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100,
    ])->assertCreated();

    $this->call('PUT', $session->json('upload.parts.0.url'), [], [], [], [], $bytes)
        ->assertStatus(413)->assertJsonPath('code', 'payload_too_large')->assertJsonPath('max_bytes', 100);

    expect(Storage::disk('media')->allFiles())->toBe([]);
});

it('needs a name, a type and a size to start', function () {
    $this->postJson('/app/media', [])
        ->assertStatus(422)->assertJsonValidationErrors(['filename', 'content_type', 'size_bytes']);

    $this->postJson('/app/media', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 0])
        ->assertStatus(422)->assertJsonValidationErrors('size_bytes');
});

it('keeps only the file name, without any path', function () {
    $response = $this->upload($this->team, $this->jpeg(), '..\\..\\secret/../evil.jpg')->assertOk();

    expect($response->json('filename'))->toBe('evil.jpg');
});
