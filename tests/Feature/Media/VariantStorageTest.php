<?php

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Entitlements\UsageMeter;
use App\Models\Media;
use App\Models\MediaVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

/*
| Thumbnails and video posters (media_variants) take up storage like the
| files they belong to: counted when they are made, given back when they
| or their file go, and recounted for the rows that came before.
*/
beforeEach(function () {
    Storage::fake('media');

    [$this->user, $this->team] = $this->workspace();
    $this->planFor($this->team, [Limit::MediaStorage->value => 1]);
    $this->actingAs($this->user);

    $this->used = function (): int {
        app(Entitlements::class)->flush();

        return app(UsageMeter::class)->used($this->team, Limit::MediaStorage);
    };

    // A derived file written the way a later transcode would be.
    $this->variant = fn (Media $media, string $profile, ?int $bytes) => MediaVariant::query()->create([
        'media_id' => $media->id, 'profile' => $profile, 'status' => MediaVariant::READY,
        'storage_key' => "{$media->storage_key}.{$profile}", 'mime' => 'image/webp', 'size_bytes' => $bytes,
    ]);
});

it('counts the thumbnail of an upload towards the workspace\'s storage', function () {
    $bytes = $this->jpeg(1600, 800);
    $media = $this->uploaded($this->team, $bytes);

    $thumbnail = MediaVariant::query()->where('media_id', $media->id)->sole();
    $stored = strlen((string) Storage::disk('media')->get((string) $thumbnail->storage_key));

    expect($stored)->toBeGreaterThan(0)
        ->and($thumbnail->size_bytes)->toBe($stored)
        ->and($media->variants_bytes)->toBe($stored)
        ->and($media->size_bytes)->toBe(strlen($bytes))
        ->and(($this->used)())->toBe(strlen($bytes) + $stored);

    $this->getJson('/app/media')->assertOk()->assertJsonPath('usage.used', strlen($bytes) + $stored);
});

it('adds up every derived file, and follows them as they change and go', function () {
    $media = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => 10_000]);

    $thumbnail = ($this->variant)($media, 'thumb', 700);
    $poster = ($this->variant)($media, 'poster', 2_300);
    // One that is still being made has no size yet.
    ($this->variant)($media, 'ig_reel_h264', null);

    expect($media->fresh()->variants_bytes)->toBe(3_000)->and(($this->used)())->toBe(13_000);

    // Made again, larger.
    $thumbnail->update(['size_bytes' => 900]);

    expect($media->fresh()->variants_bytes)->toBe(3_200)->and(($this->used)())->toBe(13_200);

    $poster->delete();

    expect($media->fresh()->variants_bytes)->toBe(900)->and(($this->used)())->toBe(10_900);

    // Counting them does not look like somebody changed the file.
    expect($media->fresh()->updated_at->equalTo($media->updated_at))->toBeTrue();
});

it('holds the derived files of what is already there against the plan', function () {
    $gigabyte = 1024 ** 3;
    $media = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => $gigabyte - 1000]);
    ($this->variant)($media, 'thumb', 400);

    $start = fn (int $bytes) => $this->postJson('/app/media', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => $bytes]);

    // 600 bytes are left, not 1000.
    $start(601)->assertStatus(402)->assertJsonPath('code', 'plan_limit_reached')->assertJsonPath('used', $gigabyte - 600);
    $start(600)->assertCreated();
});

it('gives the space of a file and its thumbnail back when the file is deleted, failed or pruned', function () {
    $kept = $this->uploaded($this->team, $this->jpeg(800, 600));
    $gone = $this->uploaded($this->team, $this->png(640, 400), 'b.png', 'image/png');

    $keptBytes = $kept->size_bytes + $kept->variants_bytes;

    expect($gone->variants_bytes)->toBeGreaterThan(0)
        ->and(($this->used)())->toBe($keptBytes + $gone->size_bytes + $gone->variants_bytes);

    $this->deleteJson("/app/media/{$gone->id}")->assertNoContent();

    expect(($this->used)())->toBe($keptBytes);

    $this->artisan('media:prune', ['--deleted-now' => true])->assertSuccessful();

    expect(Media::query()->find($gone->id))->toBeNull()->and(($this->used)())->toBe($keptBytes);

    // A file that is refused keeps nothing, and counts nothing.
    $this->upload($this->team, 'not an image at all', 'x.jpg', 'image/jpeg')->assertOk()->assertJsonPath('status', 'failed');

    expect(Media::query()->where('status', 'failed')->sole()->variants_bytes)->toBe(0)
        ->and(($this->used)())->toBe($keptBytes);
});

it('recounts the files that were in the library before thumbnails were counted', function () {
    [, $other] = $this->workspace();

    $first = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => 5_000]);
    $second = Media::factory()->create(['team_id' => $other->id, 'size_bytes' => 8_000]);
    $bare = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => 1_000]);
    $drifted = Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => 2_000]);

    // Rows as they were before the column existed: variants written, nothing counted.
    $insert = fn (Media $media, string $profile, ?int $bytes) => DB::table('media_variants')->insert([
        'id' => (string) str()->uuid(), 'media_id' => $media->id, 'profile' => $profile, 'status' => 'ready',
        'storage_key' => "{$media->storage_key}.{$profile}", 'mime' => 'image/webp', 'size_bytes' => $bytes,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $insert($first, 'thumb', 400);
    $insert($first, 'poster', 600);
    $insert($second, 'thumb', 250);
    // Its size was never written down: it is read from storage.
    $insert($bare, 'thumb', null);
    Storage::disk('media')->put("{$bare->storage_key}.thumb", str_repeat('x', 120));
    // A count that no longer matches anything.
    DB::table('media')->where('id', $drifted->id)->update(['variants_bytes' => 999]);

    expect(($this->used)())->toBe(5_000 + 1_000 + 2_000 + 999);

    // Looking first changes nothing.
    $this->artisan('media:recount-storage', ['--dry-run' => true])->expectsOutputToContain('Would recount')->assertSuccessful();

    expect($first->fresh()->variants_bytes)->toBe(0)->and($drifted->fresh()->variants_bytes)->toBe(999);

    $this->artisan('media:recount-storage')
        ->expectsOutputToContain('Recounted 4 file(s): +371 bytes of thumbnails and posters (1 size(s) read from storage).')
        ->assertSuccessful();

    expect($first->fresh()->variants_bytes)->toBe(1_000)
        ->and($second->fresh()->variants_bytes)->toBe(250)
        ->and($bare->fresh()->variants_bytes)->toBe(120)
        ->and($drifted->fresh()->variants_bytes)->toBe(0)
        ->and(($this->used)())->toBe(5_000 + 1_000 + 1_000 + 120 + 2_000)
        ->and(app(UsageMeter::class)->used($other, Limit::MediaStorage))->toBe(8_250);

    // Running it again finds nothing to do.
    $this->artisan('media:recount-storage')->expectsOutputToContain('Recounted 0 file(s)')->assertSuccessful();
});
