<?php

use App\Enums\MediaStatus;
use App\Enums\TeamRole;
use App\Models\Media;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Media\UploadsMedia;

uses(ConnectsChannels::class, UploadsMedia::class);

beforeEach(function () {
    Storage::fake('media');
});

/**
 * Add a member with a role to an existing workspace and make it their current one.
 */
function mediaMember($team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);
    $user->switchTeam($team);

    return $user->fresh();
}

describe('workspace isolation', function () {
    beforeEach(function () {
        [$this->user, $this->team] = $this->workspace();
        [$this->other, $this->otherTeam] = $this->workspace();

        $this->foreign = Media::factory()->create([
            'team_id' => $this->otherTeam->id,
            'uploaded_by' => $this->other->id,
            'original_name' => 'their-secret.jpg',
            'alt_text' => 'Private',
        ]);

        $this->actingAs($this->user);
    });

    it('never lists another workspace\'s media', function () {
        $own = Media::factory()->create(['team_id' => $this->team->id, 'original_name' => 'ours.jpg']);

        $this->getJson('/app/media')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);

        $this->getJson('/app/media?search=secret')->assertOk()->assertJsonCount(0, 'data');
    });

    it('answers "not found" for another workspace\'s media through your own workspace', function () {
        $base = "/app/media/{$this->foreign->id}";

        $this->getJson($base)->assertNotFound();
        $this->patchJson($base, ['alt_text' => 'Mine now'])->assertNotFound();
        $this->deleteJson($base)->assertNotFound();
        $this->postJson("{$base}/complete", ['parts' => [['part_number' => 1, 'etag' => 'x']]])->assertNotFound();

        expect($this->foreign->fresh()->alt_text)->toBe('Private')
            ->and($this->foreign->fresh()->deleted_at)->toBeNull();
    });

    it('refuses any request to a workspace you are not a member of', function () {
        $base = '/app/media';
        $in = "?workspace={$this->otherTeam->slug}";

        $this->getJson($base.$in)->assertForbidden();
        $this->postJson($base.$in, ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 10])->assertForbidden();
        $this->getJson("{$base}/{$this->foreign->id}{$in}")->assertForbidden();
        $this->patchJson("{$base}/{$this->foreign->id}{$in}", ['alt_text' => 'Mine now'])->assertForbidden();
        $this->deleteJson("{$base}/{$this->foreign->id}{$in}")->assertForbidden();

        expect(Media::query()->where('team_id', $this->otherTeam->id)->count())->toBe(1)
            ->and($this->foreign->fresh()->deleted_at)->toBeNull();
    });

    it('does not let an upload session of another workspace be completed or filled', function () {
        $bytes = $this->jpeg();

        // The other workspace opens a session.
        $this->actingAs($this->other);
        $session = $this->postJson('/app/media', [
            'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes),
        ])->assertCreated();

        $this->actingAs($this->user);

        $this->postJson("/app/media/{$session->json('id')}/complete", [
            'parts' => [['part_number' => 1, 'etag' => 'x']],
        ])->assertNotFound();

        // A part address only works with its signature: it cannot be rebuilt for another upload.
        $own = $this->postJson('/app/media', [
            'filename' => 'b.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes),
        ])->assertCreated();

        $forged = str_replace($own->json('id'), $session->json('id'), $own->json('upload.parts.0.url'));

        $this->call('PUT', $forged, [], [], [], [], $bytes)->assertForbidden();

        expect(Media::query()->find($session->json('id'))->status)->toBe(MediaStatus::AwaitingUpload)
            ->and(Storage::disk('media')->allFiles())->toBe([]);
    });

    it('requires signing in', function () {
        auth()->logout();

        $this->getJson('/app/media')->assertUnauthorized();
        $this->postJson('/app/media', [])->assertUnauthorized();
    });
});

describe('roles', function () {
    beforeEach(function () {
        [$this->owner, $this->team] = $this->workspace();
    });

    it('lets a viewer look but not upload, edit or delete', function () {
        $media = Media::factory()->create(['team_id' => $this->team->id, 'uploaded_by' => $this->owner->id]);

        $this->actingAs(mediaMember($this->team, TeamRole::Viewer));

        $this->getJson('/app/media')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_manage', false);
        $this->getJson("/app/media/{$media->id}")->assertOk();

        $this->postJson('/app/media', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 10])->assertForbidden();
        $this->patchJson("/app/media/{$media->id}", ['alt_text' => 'x'])->assertForbidden();
        $this->deleteJson("/app/media/{$media->id}")->assertForbidden();

        expect(Media::query()->count())->toBe(1)->and($media->fresh()->deleted_at)->toBeNull();
    });

    it('lets a contributor upload, and manage only their own files', function () {
        $theirs = Media::factory()->create(['team_id' => $this->team->id, 'uploaded_by' => $this->owner->id]);

        $this->actingAs(mediaMember($this->team, TeamRole::Contributor));

        $own = $this->uploaded($this->team, $this->jpeg());

        $this->patchJson("/app/media/{$own->id}", ['alt_text' => 'A latte'])
            ->assertOk()->assertJsonPath('alt_text', 'A latte')->assertJsonPath('can_manage', true);

        $this->patchJson("/app/media/{$theirs->id}", ['alt_text' => 'x'])->assertForbidden();
        $this->deleteJson("/app/media/{$theirs->id}")->assertForbidden();
        $this->getJson("/app/media/{$theirs->id}")->assertOk()->assertJsonPath('can_manage', false);

        $this->deleteJson("/app/media/{$own->id}")->assertNoContent();

        expect($theirs->fresh()->deleted_at)->toBeNull()->and($own->fresh()->deleted_at)->not->toBeNull();
    });

    it('lets editors, admins and the owner manage anyone\'s files', function (TeamRole $role) {
        $contributor = mediaMember($this->team, TeamRole::Contributor);
        $media = Media::factory()->create(['team_id' => $this->team->id, 'uploaded_by' => $contributor->id]);

        $this->actingAs($role === TeamRole::Owner ? $this->owner : mediaMember($this->team, $role));

        $this->patchJson("/app/media/{$media->id}", ['alt_text' => 'Edited'])->assertOk();
        $this->deleteJson("/app/media/{$media->id}")->assertNoContent();

        expect($media->fresh()->deleted_at)->not->toBeNull();
    })->with([TeamRole::Editor, TeamRole::Admin, TeamRole::Owner]);

    it('lets only the member who started an upload complete it', function () {
        $bytes = $this->jpeg();

        $this->actingAs(mediaMember($this->team, TeamRole::Contributor));
        $session = $this->postJson('/app/media', [
            'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes),
        ])->assertCreated();
        $parts = $this->putParts($session, $bytes);

        $this->actingAs($this->owner);
        $this->postJson("/app/media/{$session->json('id')}/complete", ['parts' => $parts])->assertForbidden();
    });
});
