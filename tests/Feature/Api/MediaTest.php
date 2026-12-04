<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Enums\MediaStatus;
use App\Models\Media;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Media\UploadsMedia;

uses(UsesApi::class, UploadsMedia::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Storage::fake('media');

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->key = $this->apiKey($this->user, $this->team, [ApiScope::MediaRead, ApiScope::MediaWrite]);

    $this->session = fn (string $bytes, string $filename = 'photo.jpg', string $type = 'image/jpeg') => $this->api($this->key, 'POST', 'media', [
        'filename' => $filename,
        'content_type' => $type,
        'size_bytes' => strlen($bytes),
    ]);
});

/*
| E12, E13, E14 · upload, complete, read
*/
it('uploads a file through a session, its parts and a completion call', function () {
    $bytes = $this->jpeg(800, 600);

    $session = ($this->session)($bytes, 'Launch photo.jpg')->assertCreated()
        ->assertJsonPath('status', 'awaiting_upload')
        ->assertJsonPath('kind', 'image')
        ->assertJsonPath('filename', 'Launch photo.jpg')
        ->assertJsonPath('url', null)
        ->assertJsonPath('upload.expires_at', '2026-11-18T03:00:00Z')
        ->assertJsonCount(1, 'upload.parts')
        ->assertJsonPath('upload.parts.0.part_number', 1);

    $id = $session->json('id');
    $media = Media::query()->findOrFail($this->uuid(PublicId::MEDIA, $id));

    expect($id)->toStartWith('med_')
        ->and($media->team_id)->toBe($this->team->id)
        ->and($media->uploaded_by)->toBe($this->user->id);

    $this->api($this->key, 'GET', "media/{$id}")->assertOk()->assertJsonPath('status', 'awaiting_upload');

    $completed = $this->api($this->key, 'POST', "media/{$id}/complete", ['parts' => $this->putParts($session, $bytes)])
        ->assertOk()
        ->assertJsonPath('id', $id)
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('content_type', 'image/jpeg')
        ->assertJsonPath('size_bytes', strlen($bytes))
        ->assertJsonPath('width', 800)
        ->assertJsonPath('height', 600)
        ->assertJsonPath('error', null)
        ->assertJsonPath('created_at', '2026-11-18T02:00:00Z');

    expect(array_keys($completed->json()))->toBe(['id', 'status', 'kind', 'filename', 'content_type', 'size_bytes', 'width', 'height', 'duration_ms', 'alt_text', 'url', 'thumbnail_url', 'error', 'created_at', 'updated_at'])
        ->and($completed->json('url'))->toContain('signature=')
        ->and($media->fresh()->status)->toBe(MediaStatus::Ready);

    $this->api($this->key, 'GET', "media/{$id}")->assertOk()->assertJsonPath('status', 'ready');
});

it('can put the uploaded file on a post', function () {
    $this->fakePlatform();
    $channel = $this->fakeChannel($this->team);
    $bytes = $this->jpeg();

    $session = ($this->session)($bytes)->assertCreated();
    $this->api($this->key, 'POST', 'media/'.$session->json('id').'/complete', ['parts' => $this->putParts($session, $bytes)])->assertOk();

    $this->api($this->apiKey($this->user, $this->team), 'POST', 'posts', [
        'text' => 'With a picture',
        'media' => [['media_id' => $session->json('id'), 'alt_text' => 'A picture']],
        'targets' => [['channel_id' => $this->chId($channel->id)]],
        'schedule' => ['mode' => 'at', 'at' => '2026-12-01T01:00:00Z'],
    ])->assertCreated()
        ->assertJsonPath('status', 'scheduled')
        ->assertJsonPath('media', [['media_id' => $session->json('id'), 'alt_text' => 'A picture']]);
});

it('refuses a second completion and a file type it does not take', function () {
    $bytes = $this->jpeg();
    $session = ($this->session)($bytes)->assertCreated();
    $parts = ['parts' => $this->putParts($session, $bytes)];

    $this->api($this->key, 'POST', 'media/'.$session->json('id').'/complete', $parts)->assertOk();

    $this->api($this->key, 'POST', 'media/'.$session->json('id').'/complete', $parts)
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'invalid_state')
        ->assertJsonPath('allowed_statuses', ['awaiting_upload'])
        ->assertJsonStructure(['request_id']);

    ($this->session)('MZ', 'setup.exe', 'application/x-msdownload')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.0.field', 'content_type');

    $this->api($this->key, 'POST', 'media', ['filename' => 'a.jpg'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0', ['field' => 'content_type', 'code' => 'required', 'message' => 'The content type field is required.']);

    $this->api($this->key, 'POST', 'media', ['source_url' => 'https://example.com/a.jpg'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.0.field', 'source_url');
});

it('refuses an upload that does not fit the plan\'s storage', function () {
    $this->team->forceFill(['limit_overrides' => [...$this->team->limit_overrides, 'media.storage_gb' => ['value' => 0]]])->save();
    app()->forgetScopedInstances();

    ($this->session)($this->jpeg())
        ->assertStatus(402)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'media_storage_bytes')
        ->assertJsonStructure(['request_id', 'used', 'allowed']);
});

it('keeps media inside its workspace', function () {
    [$other, $otherTeam] = $this->apiWorkspace();
    $bytes = $this->jpeg();

    $session = ($this->session)($bytes)->assertCreated();
    $theirs = $this->apiKey($other, $otherTeam);

    $this->api($theirs, 'GET', 'media/'.$session->json('id'))->assertNotFound()->assertJsonPath('code', 'resource_not_found')->assertJsonPath('resource', 'media');
    $this->api($theirs, 'POST', 'media/'.$session->json('id').'/complete', ['parts' => [['part_number' => 1, 'etag' => 'x']]])->assertNotFound();

    expect(Media::query()->sole()->status)->toBe(MediaStatus::AwaitingUpload);
});
