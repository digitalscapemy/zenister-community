<?php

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

afterEach(fn () => Media::resolveInUseUsing(null));

it('lists the library newest first, a page at a time', function () {
    foreach (range(1, 5) as $i) {
        Media::factory()->create([
            'team_id' => $this->team->id,
            'original_name' => "file-{$i}.jpg",
            'created_at' => now()->subMinutes(10 - $i),
        ]);
    }

    $first = $this->getJson('/app/media?limit=2')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.filename', 'file-5.jpg')
        ->assertJsonPath('data.1.filename', 'file-4.jpg')
        ->assertJsonStructure(['data' => [['id', 'status', 'kind', 'filename', 'content_type', 'size_bytes', 'width', 'height', 'duration_ms', 'alt_text', 'url', 'thumbnail_url', 'error', 'uploaded_by', 'can_manage', 'created_at', 'updated_at']], 'next_cursor', 'usage' => ['used', 'allowed'], 'limits' => ['image' => ['max_bytes', 'content_types']]]);

    expect($first->json('next_cursor'))->toBeString();

    $second = $this->getJson('/app/media?limit=2&cursor='.urlencode($first->json('next_cursor')))->assertOk()
        ->assertJsonPath('data.0.filename', 'file-3.jpg')
        ->assertJsonPath('data.1.filename', 'file-2.jpg');

    $this->getJson('/app/media?limit=2&cursor='.urlencode($second->json('next_cursor')))->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.filename', 'file-1.jpg')
        ->assertJsonPath('next_cursor', null);
});

it('leaves out deleted, failed and unfinished uploads', function () {
    $ready = Media::factory()->create(['team_id' => $this->team->id]);
    Media::factory()->deleted()->create(['team_id' => $this->team->id]);
    Media::factory()->failed()->create(['team_id' => $this->team->id]);
    Media::factory()->awaitingUpload()->create(['team_id' => $this->team->id]);

    $this->getJson('/app/media')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $ready->id);
});

it('searches the file name and the alt text, whatever the case', function () {
    Media::factory()->create(['team_id' => $this->team->id, 'original_name' => 'Summer-Sale.jpg']);
    Media::factory()->create(['team_id' => $this->team->id, 'original_name' => 'IMG_0042.jpg', 'alt_text' => 'A cup of latte on a wooden table']);
    Media::factory()->create(['team_id' => $this->team->id, 'original_name' => '100%_off.jpg']);

    $this->getJson('/app/media?search=summer')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.filename', 'Summer-Sale.jpg');

    $this->getJson('/app/media?search=LATTE')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.filename', 'IMG_0042.jpg');

    // "%" and "_" are looked for as typed, not as wildcards.
    $this->getJson('/app/media?search='.urlencode('100%_'))->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.filename', '100%_off.jpg');

    $this->getJson('/app/media?search=nothing')->assertOk()->assertJsonCount(0, 'data');
});

it('filters by kind', function () {
    Media::factory()->create(['team_id' => $this->team->id]);
    Media::factory()->video()->create(['team_id' => $this->team->id]);
    Media::factory()->create(['team_id' => $this->team->id, 'kind' => 'gif', 'mime' => 'image/gif']);

    $this->getJson('/app/media?kind[]=video')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'video');

    $this->getJson('/app/media?kind[]=image&kind[]=gif')->assertOk()->assertJsonCount(2, 'data');

    $this->getJson('/app/media?kind[]=audio')->assertStatus(422);
});

it('saves and clears the alt text', function () {
    $media = Media::factory()->create(['team_id' => $this->team->id, 'uploaded_by' => $this->user->id]);
    $url = "/app/media/{$media->id}";

    $this->patchJson($url, ['alt_text' => '  A latte on a wooden table  '])
        ->assertOk()->assertJsonPath('alt_text', 'A latte on a wooden table');

    expect($media->fresh()->alt_text)->toBe('A latte on a wooden table');

    $this->patchJson($url, ['alt_text' => ''])->assertOk()->assertJsonPath('alt_text', null);
    $this->patchJson($url, ['alt_text' => str_repeat('a', 1001)])->assertStatus(422);
    $this->patchJson($url, [])->assertStatus(422);
});

it('deletes a file from the library and records it', function () {
    $media = $this->uploaded($this->team, $this->jpeg());

    $this->deleteJson("/app/media/{$media->id}")->assertNoContent();

    expect($media->fresh()->deleted_at)->not->toBeNull();

    $this->getJson('/app/media')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/app/media/{$media->id}")->assertNotFound();
    $this->deleteJson("/app/media/{$media->id}")->assertNotFound();

    $entry = auditEntry('media.deleted');

    expect($entry)->not->toBeNull()
        ->and($entry->team_id)->toBe($this->team->id)
        ->and($entry->actor_id)->toBe($this->user->id)
        ->and($entry->subject_id)->toBe($media->id);
});

it('refuses to delete a file that a post still needs', function () {
    $media = Media::factory()->create(['team_id' => $this->team->id, 'uploaded_by' => $this->user->id]);

    expect($media->isInUse())->toBeFalse();

    Media::resolveInUseUsing(fn (Media $candidate) => $candidate->is($media));

    $this->deleteJson("/app/media/{$media->id}")
        ->assertStatus(409)
        ->assertJsonPath('code', 'resource_in_use');

    expect($media->fresh()->deleted_at)->toBeNull()->and(auditEntry('media.deleted'))->toBeNull();
});

it('removes deleted files from storage a week later, and unfinished uploads after a day', function () {
    $kept = $this->uploaded($this->team, $this->jpeg());
    $recent = $this->uploaded($this->team, $this->png(), 'b.png', 'image/png');
    $old = $this->uploaded($this->team, $this->gif(), 'c.gif', 'image/gif');
    $oldThumbnail = $old->thumbnail->storage_key;

    $recent->forceFill(['deleted_at' => now()->subDays(6)])->save();
    $old->forceFill(['deleted_at' => now()->subDays(8)])->save();

    $abandoned = Media::factory()->awaitingUpload()->create(['team_id' => $this->team->id, 'created_at' => now()->subHours(25)]);
    Storage::disk('media')->put(".uploads/{$abandoned->id}/1", 'half a file');
    $open = Media::factory()->awaitingUpload()->create(['team_id' => $this->team->id]);
    $failed = Media::factory()->failed()->create(['team_id' => $this->team->id, 'created_at' => now()->subHours(25)]);

    $this->artisan('media:prune')->assertSuccessful();

    $disk = Storage::disk('media');

    expect(Media::query()->find($old->id))->toBeNull()
        ->and(MediaVariant::query()->where('media_id', $old->id)->count())->toBe(0)
        ->and($disk->exists($old->storage_key))->toBeFalse()
        ->and($disk->exists($oldThumbnail))->toBeFalse()
        ->and(Media::query()->find($abandoned->id))->toBeNull()
        ->and($disk->exists(".uploads/{$abandoned->id}/1"))->toBeFalse()
        ->and(Media::query()->find($failed->id))->toBeNull()
        // Not yet due.
        ->and($disk->exists($recent->storage_key))->toBeTrue()
        ->and(Media::query()->find($recent->id))->not->toBeNull()
        ->and(Media::query()->find($open->id))->not->toBeNull()
        ->and($disk->exists($kept->storage_key))->toBeTrue();
});

it('drops a cancelled upload at once, parts and all', function () {
    config(['media.part_size' => 1024]);

    $bytes = $this->png().random_bytes(1500);

    $session = $this->postJson('/app/media', [
        'filename' => 'a.png', 'content_type' => 'image/png', 'size_bytes' => strlen($bytes),
    ])->assertCreated();

    $this->putParts($session, $bytes);

    expect(Storage::disk('media')->allFiles('.uploads'))->not->toBe([]);

    $this->deleteJson("/app/media/{$session->json('id')}")->assertNoContent();

    expect(Media::query()->find($session->json('id')))->toBeNull()
        ->and(Storage::disk('media')->allFiles())->toBe([])
        // Nothing was uploaded, so there is nothing to record.
        ->and(auditEntry('media.deleted'))->toBeNull();
});
