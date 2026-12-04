<?php

use App\Enums\MediaStatus;
use App\Models\Media;
use App\Models\MediaVariant;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

beforeEach(function () {
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->actingAs($this->user);
});

it('uploads an image through a session, its parts and a completion call', function () {
    $bytes = $this->jpeg(800, 600);

    $session = $this->postJson('/app/media', [
        'filename' => 'Launch photo.jpg',
        'content_type' => 'image/jpeg',
        'size_bytes' => strlen($bytes),
    ])->assertCreated()
        ->assertJsonPath('status', 'awaiting_upload')
        ->assertJsonPath('kind', 'image')
        ->assertJsonPath('filename', 'Launch photo.jpg')
        ->assertJsonPath('url', null)
        ->assertJsonCount(1, 'upload.parts')
        ->assertJsonPath('upload.parts.0.part_number', 1);

    $response = $this->postJson("/app/media/{$session->json('id')}/complete", [
        'parts' => $this->putParts($session, $bytes),
    ])->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('kind', 'image')
        ->assertJsonPath('content_type', 'image/jpeg')
        ->assertJsonPath('size_bytes', strlen($bytes))
        ->assertJsonPath('width', 800)
        ->assertJsonPath('height', 600)
        ->assertJsonPath('error', null)
        ->assertJsonPath('uploaded_by.id', $this->user->id)
        ->assertJsonPath('can_manage', true);

    expect($response->json('url'))->toContain('/_media/files/')->toContain('signature=')
        ->and($response->json('thumbnail_url'))->toContain('.thumb.webp');

    $media = Media::query()->findOrFail($response->json('id'));

    expect($media->status)->toBe(MediaStatus::Ready)
        ->and($media->team_id)->toBe($this->team->id)
        ->and($media->uploaded_by)->toBe($this->user->id)
        ->and($media->mime_type)->toBe('image/jpeg')
        ->and($media->checksum)->toBe(hash('sha256', $bytes))
        ->and($media->upload_id)->toBeNull()
        ->and($media->storage_key)->toStartWith("w{$this->team->id}/")
        ->and(Storage::disk('media')->get($media->storage_key))->toBe($bytes)
        ->and(stream_get_contents($media->readStream()))->toBe($bytes)
        // The parts are gone once the file is assembled.
        ->and(Storage::disk('media')->allFiles('.uploads'))->toBe([]);

    $entry = auditEntry('media.uploaded');

    expect($entry)->not->toBeNull()
        ->and($entry->team_id)->toBe($this->team->id)
        ->and($entry->actor_id)->toBe($this->user->id)
        ->and($entry->subject_id)->toBe($media->id);
});

it('makes a small WebP thumbnail of an image', function () {
    $media = $this->uploaded($this->team, $this->jpeg(1600, 800));

    $thumbnail = MediaVariant::query()->where('media_id', $media->id)->where('profile', 'thumb')->sole();

    expect($thumbnail->status)->toBe('ready')
        ->and($thumbnail->mime)->toBe('image/webp')
        ->and($thumbnail->width)->toBe(480)
        ->and($thumbnail->height)->toBe(240);

    $info = getimagesizefromstring(Storage::disk('media')->get($thumbnail->storage_key));

    expect($info['mime'])->toBe('image/webp')
        ->and($info[0])->toBe(480)
        ->and($info[1])->toBe(240)
        ->and($media->thumbnailUrl())->toContain('.thumb.webp');
});

it('puts a file together from several parts', function () {
    config(['media.part_size' => 1024]);

    $bytes = $this->png(320, 200).random_bytes(2500);

    $session = $this->postJson('/app/media', [
        'filename' => 'big.png', 'content_type' => 'image/png', 'size_bytes' => strlen($bytes),
    ])->assertCreated();

    expect(count($session->json('upload.parts')))->toBe((int) ceil(strlen($bytes) / 1024))->toBeGreaterThan(2);

    $response = $this->postJson("/app/media/{$session->json('id')}/complete", [
        'parts' => $this->putParts($session, $bytes),
    ])->assertOk()->assertJsonPath('status', 'ready')->assertJsonPath('content_type', 'image/png');

    $media = Media::query()->findOrFail($response->json('id'));

    expect(Storage::disk('media')->get($media->storage_key))->toBe($bytes)
        ->and($media->checksum)->toBe(hash('sha256', $bytes));
});

it('takes GIFs, videos and PDFs, and names their kind from the bytes', function (string $file, string $name, string $type, string $kind, bool $thumbnail) {
    $response = $this->upload($this->team, $this->{$file}(), $name, $type)->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('kind', $kind)
        ->assertJsonPath('content_type', $type);

    expect($response->json('thumbnail_url') !== null)->toBe($thumbnail);
})->with([
    'gif' => ['gif', 'loop.gif', 'image/gif', 'gif', true],
    // ffmpeg is switched off for the suite (phpunit.xml): a video is stored without size, duration or poster. VideoTest covers the rest.
    'mp4' => ['mp4', 'clip.mp4', 'video/mp4', 'video', false],
    'pdf' => ['pdf', 'deck.pdf', 'application/pdf', 'document', false],
]);

it('records the real type when the claim names another allowed one', function () {
    // A PNG sent as "image/jpeg".
    $this->upload($this->team, $this->png(), 'really-a-png.jpg', 'image/jpeg')->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('content_type', 'image/png');
});

it('takes the location out of a JPEG and keeps it the right way up', function () {
    $bytes = $this->jpegWithLocation(400, 200);
    $source = tempnam(sys_get_temp_dir(), 'exif');
    file_put_contents($source, $bytes);

    // The sample really carries a position before it is uploaded.
    expect(exif_read_data($source, null, true))->toHaveKey('GPS');

    $response = $this->upload($this->team, $bytes)->assertOk()
        ->assertJsonPath('status', 'ready')
        // Orientation 6: shown turned, so width and height swap.
        ->assertJsonPath('width', 200)
        ->assertJsonPath('height', 400);

    $media = Media::query()->findOrFail($response->json('id'));
    $stored = Storage::disk('media')->get($media->storage_key);
    file_put_contents($source, $stored);

    $exif = exif_read_data($source, null, true);
    unlink($source);

    expect($exif)->not->toHaveKey('GPS')
        ->and($exif['IFD0']['Orientation'])->toBe(6)
        ->and($media->probe)->toBe(['location_removed' => true])
        ->and($media->size_bytes)->toBe(strlen($stored))
        ->and($media->checksum)->toBe(hash('sha256', $stored))
        // The pixels are untouched: only metadata bytes were dropped.
        ->and(strlen($stored))->toBeLessThan(strlen($bytes))
        ->and(getimagesizefromstring($stored)[0])->toBe(400);

    // The thumbnail is turned upright.
    expect($media->thumbnail->width)->toBe(200)->and($media->thumbnail->height)->toBe(400);
});

it('completes an upload only once', function () {
    $media = $this->uploaded($this->team, $this->jpeg());

    $this->postJson("/app/media/{$media->id}/complete", [
        'parts' => [['part_number' => 1, 'etag' => 'x']],
    ])->assertStatus(409)->assertJsonPath('code', 'invalid_state')->assertJsonPath('current_status', 'ready');
});

it('refuses to complete an upload with missing or damaged parts', function () {
    config(['media.part_size' => 1024]);

    $bytes = $this->png().random_bytes(1500);

    $session = $this->postJson('/app/media', [
        'filename' => 'a.png', 'content_type' => 'image/png', 'size_bytes' => strlen($bytes),
    ])->assertCreated();

    $parts = $this->putParts($session, $bytes);
    $url = "/app/media/{$session->json('id')}/complete";

    $this->postJson($url, ['parts' => array_slice($parts, 1)])
        ->assertStatus(422)->assertJsonPath('code', 'upload_incomplete');

    $damaged = $parts;
    $damaged[0]['etag'] = '"'.md5('something else').'"';

    $this->postJson($url, ['parts' => $damaged])
        ->assertStatus(422)->assertJsonPath('code', 'upload_incomplete');

    // The session is still open, so the right parts finish it.
    $this->postJson($url, ['parts' => $parts])->assertOk()->assertJsonPath('status', 'ready');
});

it('refuses to complete an upload session that has expired', function () {
    $bytes = $this->jpeg();

    $session = $this->postJson('/app/media', [
        'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes),
    ])->assertCreated();

    $parts = $this->putParts($session, $bytes);

    $this->travel(61)->minutes();

    $this->postJson("/app/media/{$session->json('id')}/complete", ['parts' => $parts])
        ->assertStatus(409)->assertJsonPath('code', 'invalid_state');
});

it('checks the file on the queue when processing is queued', function () {
    config(['media.processing' => 'queue', 'queue.default' => 'sync']);

    // The sync queue runs the job at once; the answer still says "processing".
    $response = $this->upload($this->team, $this->jpeg())->assertOk();

    expect(Media::query()->findOrFail($response->json('id'))->status)->toBe(MediaStatus::Ready);

    $this->getJson("/app/media/{$response->json('id')}")
        ->assertOk()->assertJsonPath('status', 'ready');
});
