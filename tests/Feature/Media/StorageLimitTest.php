<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use App\Enums\AdminRole;
use App\Media\MediaStorage;
use App\Models\Media;
use App\Models\MediaVariant;
use Aws\Command;
use Aws\S3\Exception\S3Exception;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

const MEDIA_GIGABYTE = 1024 ** 3;

beforeEach(function () {
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->planFor($this->team, [Limit::MediaStorage->value => 1]);
    $this->actingAs($this->user);
});

function startMediaUpload($test, int $bytes)
{
    return $test->postJson('/app/media', [
        'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => $bytes,
    ]);
}

it('lets an upload fill the plan exactly, and refuses one byte more', function () {
    $existing = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => MEDIA_GIGABYTE - 1000]);

    startMediaUpload($this, 1001)
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'media_storage_bytes')
        ->assertJsonPath('used', MEDIA_GIGABYTE - 1000)
        ->assertJsonPath('allowed', MEDIA_GIGABYTE);

    expect(Media::query()->count())->toBe(1);

    startMediaUpload($this, 1000)->assertCreated();

    // The open upload holds its space: nothing else fits now.
    startMediaUpload($this, 1)->assertStatus(402);

    expect(app(UsageMeter::class)->used($this->team, Limit::MediaStorage))->toBe(MEDIA_GIGABYTE);
});

it('frees the space when a file is deleted', function () {
    $existing = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => MEDIA_GIGABYTE]);

    startMediaUpload($this, 1)->assertStatus(402);

    $this->deleteJson("/app/media/{$existing->id}")->assertNoContent();

    expect(app(UsageMeter::class)->used($this->team, Limit::MediaStorage))->toBe(0);

    startMediaUpload($this, 1)->assertCreated();
});

it('reports the bytes really stored as usage', function () {
    $first = $this->jpeg(800, 600);
    $second = $this->png();

    $this->upload($this->team, $first)->assertOk();
    $this->upload($this->team, $second, 'b.png', 'image/png')->assertOk();

    // Not counted: failed, deleted, and another workspace's files.
    Media::factory()->failed()->create(['team_id' => $this->team->id, 'size_bytes' => 5000]);
    Media::factory()->deleted()->create(['team_id' => $this->team->id, 'size_bytes' => 7000]);
    Media::factory()->create(['size_bytes' => 9000]);

    app(Entitlements::class)->flush();

    // Each file with its thumbnail.
    $expected = strlen($first) + strlen($second) + (int) MediaVariant::query()->sum('size_bytes');

    expect(MediaVariant::query()->count())->toBe(2);

    expect(app(UsageMeter::class)->used($this->team, Limit::MediaStorage))->toBe($expected)
        ->and(app(Entitlements::class)->for($this->team)->used(Limit::MediaStorage))->toBe($expected)
        ->and(app(Entitlements::class)->for($this->team)->remaining(Limit::MediaStorage))->toBe(MEDIA_GIGABYTE - $expected);

    $this->getJson('/app/media')->assertOk()
        ->assertJsonPath('usage.used', $expected)
        ->assertJsonPath('usage.allowed', MEDIA_GIGABYTE);
});

it('gives the space of a refused file back', function () {
    $this->upload($this->team, 'not an image at all', 'x.jpg', 'image/jpeg')
        ->assertOk()->assertJsonPath('status', 'failed');

    expect(app(UsageMeter::class)->used($this->team, Limit::MediaStorage))->toBe(0);
});

it('does not limit a workspace whose plan has unlimited storage', function () {
    $this->planFor($this->team, [Limit::MediaStorage->value => null]);

    Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => 50 * MEDIA_GIGABYTE]);

    startMediaUpload($this, 1000)->assertCreated();
});

it('refuses every upload when the plan has no storage', function () {
    $this->planFor($this->team, [Limit::MediaStorage->value => 0]);

    startMediaUpload($this, 1)->assertStatus(402)->assertJsonPath('allowed', 0);
});

it('says what R2 answered to an admin, a plain sentence to everyone else, and keeps no media row', function () {
    $storage = Mockery::mock(MediaStorage::class)->makePartial();
    $storage->shouldReceive('startUpload')->andThrow(new S3Exception(
        'Access Denied',
        new Command('CreateMultipartUpload'),
        ['code' => 'AccessDenied', 'message' => 'Access Denied'],
    ));
    app()->instance(MediaStorage::class, $storage);

    startMediaUpload($this, 1000)
        ->assertStatus(503)
        ->assertJsonPath('message', 'Media storage is not available right now. Try again later.');

    $this->user->forceFill([
        'admin_role' => AdminRole::Superadmin,
        'two_factor_secret' => encrypt('secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->actingAs($this->user->fresh());

    startMediaUpload($this, 1000)
        ->assertStatus(503)
        ->assertJsonPath('message', 'Media storage refused the upload: AccessDenied (Access Denied). Check Cloudflare R2 in /admin.');

    expect(Media::query()->where('team_id', $this->team->id)->count())->toBe(0);
});
