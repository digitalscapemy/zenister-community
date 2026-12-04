<?php

use App\Api\ApiScope;
use App\Api\PublicId;
use App\Api\UploadLinks\UploadLink;
use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\MediaStatus;
use App\Enums\TeamRole;
use App\Http\Controllers\Api\Hosted\UploadLinkController;
use App\Models\ApiKey;
use App\Models\Media;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\UsesApi;
use Tests\Feature\Media\UploadsMedia;

uses(UsesApi::class, UploadsMedia::class);

/*
| Hosted media upload links (docs/API.md 4.4, E15 and E16): the API makes a
| link, a person who is not signed in drops files on its page, and the
| files land in the workspace's library as the key's member.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Storage::fake('media');
    $this->withoutVite();

    [$this->user, $this->team] = $this->apiWorkspace();
    $this->key = $this->apiKey($this->user, $this->team);

    // Make a link and split its address into the page's path and the token.
    $this->link = function (array $body = [], ?string $key = null): array {
        $response = $this->api($key ?? $this->key, 'POST', 'media/upload_links', $body)->assertCreated();

        // From here on nobody is signed in: the page is opened by a stranger to Zenister.
        Auth::forgetGuards();

        parse_str((string) parse_url($response->json('url'), PHP_URL_QUERY), $query);

        return ['id' => $response->json('id'), 'path' => parse_url($response->json('url'), PHP_URL_PATH), 'token' => $query['t'], 'url' => $response->json('url')];
    };

    $this->page = fn (array $link, string $method, string $path = '', array $data = [], ?string $token = null): TestResponse => $this->json(
        $method,
        $link['path'].$path,
        $data,
        [UploadLinkController::TOKEN_HEADER => $token ?? $link['token']],
    );

    // The three steps the page does for one file.
    $this->drop = function (array $link, string $bytes, string $filename = 'photo.jpg', string $contentType = 'image/jpeg'): TestResponse {
        $session = ($this->page)($link, 'POST', '/files', ['filename' => $filename, 'content_type' => $contentType, 'size_bytes' => strlen($bytes)])->assertCreated();

        return ($this->page)($link, 'POST', "/files/{$session->json('id')}/complete", ['parts' => $this->putParts($session, $bytes)]);
    };

    $this->overrides = function (array $overrides) {
        $this->team->forceFill(['limit_overrides' => [...$this->team->refresh()->limit_overrides, ...array_map(fn ($value) => ['value' => $value], $overrides)]])->save();
        app(Entitlements::class)->flush();
    };
});

it('makes a link whose token is stored hashed and given once', function () {
    $response = $this->api($this->key, 'POST', 'media/upload_links', ['max_files' => 3, 'expires_in_minutes' => 60])
        ->assertCreated()
        ->assertJsonPath('status', 'pending')
        ->assertJsonPath('livemode', true)
        ->assertJsonPath('max_files', 3)
        ->assertJsonPath('max_total_bytes', 2 * 1024 ** 3)
        ->assertJsonPath('media', [])
        ->assertJsonPath('expires_at', '2026-11-18T03:00:00Z')
        ->assertJsonPath('opened_at', null)
        ->assertJsonPath('completed_at', null);

    $link = UploadLink::query()->sole();
    $key = ApiKey::query()->where('token_hash', ApiKey::hash($this->key))->sole();
    parse_str((string) parse_url($response->json('url'), PHP_URL_QUERY), $query);

    expect($response->json('id'))->toBe(PublicId::encode(PublicId::UPLOAD_LINK, $link->id))
        ->and(parse_url($response->json('url'), PHP_URL_PATH))->toBe('/u/'.$response->json('id'))
        ->and(strlen($query['t']))->toBe(48)
        // Only the hash is kept, and the link remembers the key that made it.
        ->and($link->token_hash)->toBe(hash('sha256', $query['t']))
        ->and(json_encode($link->getAttributes()))->not->toContain($query['t'])
        ->and($link->api_key_id)->toBe($key->id)
        ->and($link->created_by)->toBe($this->user->id)
        ->and($link->created_via)->toBe('api')
        // Nothing of the key is in the address.
        ->and($response->json('url'))->not->toContain($this->key)->not->toContain($key->id);

    // Reading it back never gives the address again.
    $this->api($this->key, 'GET', 'media/upload_links/'.$response->json('id'))
        ->assertOk()
        ->assertJsonPath('id', $response->json('id'))
        ->assertJsonPath('url', null)
        ->assertJsonPath('status', 'pending');

    // Defaults, and the bounds.
    $this->api($this->key, 'POST', 'media/upload_links')->assertCreated()->assertJsonPath('max_files', 10)->assertJsonPath('expires_at', '2026-11-18T02:30:00Z');
    $this->api($this->key, 'POST', 'media/upload_links', ['max_files' => 21])->assertUnprocessable()->assertJsonPath('errors.0.field', 'max_files');
    $this->api($this->key, 'POST', 'media/upload_links', ['max_files' => 0])->assertUnprocessable();
    $this->api($this->key, 'POST', 'media/upload_links', ['expires_in_minutes' => 121])->assertUnprocessable()->assertJsonPath('errors.0.field', 'expires_in_minutes');
    $this->api($this->key, 'POST', 'media/upload_links', ['max_total_bytes' => 3 * 1024 ** 3])->assertUnprocessable()->assertJsonPath('errors.0.field', 'max_total_bytes');
    $this->api($this->key, 'POST', 'media/upload_links', ['redirect_url' => 'https://example.com'])->assertUnprocessable()->assertJsonPath('errors.0.code', 'unknown_field');
});

it('shows the page to whoever has the link, and to nobody without the token', function () {
    $link = ($this->link)(['max_files' => 2]);

    $this->get($link['url'])
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertInertia(fn ($page) => $page
            ->component('media/upload-link')
            ->where('link.id', $link['id'])
            ->where('link.workspace', $this->team->name)
            ->where('link.state', 'open')
            ->where('link.maxFiles', 2)
            ->where('files', [])
            ->has('limits.image.max_bytes')
            ->where('tokenHeader', 'X-Upload-Token'));

    $this->assertGuest();
    expect(UploadLink::query()->sole()->opened_at)->not->toBeNull();

    // No token, a wrong one, another link's, or an ID that is not a link.
    $other = ($this->link)();

    $this->get($link['path'])->assertNotFound();
    $this->get($link['path'].'?t='.str_repeat('a', 48))->assertNotFound();
    $this->get($link['path'].'?t='.$other['token'])->assertNotFound();
    $this->get('/u/upl_nothing?t='.$link['token'])->assertNotFound();

    ($this->page)($link, 'POST', '/files', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 10], 'wrong-token')->assertNotFound();
    ($this->page)($link, 'POST', '/done', [], $other['token'])->assertNotFound();

    expect(Media::query()->count())->toBe(0);
});

it('takes files into the library as the key\'s member, and tells the API which arrived', function () {
    $link = ($this->link)(['max_files' => 3]);
    $bytes = $this->jpeg(800, 600);

    $file = ($this->drop)($link, $bytes, 'Launch photo.jpg')
        ->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('filename', 'Launch photo.jpg')
        ->assertJsonPath('kind', 'image')
        ->assertJsonPath('link_state', 'open')
        // The page shows a preview; it is never handed the file itself.
        ->assertJsonMissingPath('url');

    $media = Media::query()->sole();

    expect($file->json('id'))->toBe($this->mediaId($media->id))
        ->and($media->team_id)->toBe($this->team->id)
        ->and($media->uploaded_by)->toBe($this->user->id)
        ->and($media->status)->toBe(MediaStatus::Ready)
        ->and($media->livemode)->toBeTrue()
        ->and(Storage::disk('media')->get($media->storage_key))->toBe($bytes);

    ($this->page)($link, 'GET', '/files/'.$file->json('id'))->assertOk()->assertJsonPath('status', 'ready');

    // The API reads the file as any other media of the workspace.
    $this->api($this->key, 'GET', 'media/upload_links/'.$link['id'])
        ->assertOk()
        ->assertJsonPath('status', 'pending')
        ->assertJsonCount(1, 'media')
        ->assertJsonPath('media.0.id', $this->mediaId($media->id))
        ->assertJsonPath('media.0.status', 'ready')
        ->assertJsonPath('media.0.filename', 'Launch photo.jpg');

    $this->api($this->key, 'GET', 'media/'.$this->mediaId($media->id))->assertOk()->assertJsonPath('status', 'ready');

    // "Done" uses the link up: nothing more goes in, and the page says so.
    Auth::forgetGuards();
    ($this->page)($link, 'POST', '/done')->assertOk()->assertJsonPath('state', 'completed');

    ($this->page)($link, 'POST', '/files', ['filename' => 'late.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100])
        ->assertStatus(410)->assertJsonPath('code', 'upload_link_completed');

    $this->get($link['url'])->assertOk()->assertInertia(fn ($page) => $page->where('link.state', 'completed')->has('files', 1));

    $this->api($this->key, 'GET', 'media/upload_links/'.$link['id'])->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('completed_at', '2026-11-18T02:00:00Z');

    expect(Media::query()->count())->toBe(1);
});

it('is used up by its last file, and counts neither refused nor withdrawn files', function () {
    $link = ($this->link)(['max_files' => 2]);

    // Not an image at all: refused when its bytes are read, so it takes no place.
    ($this->drop)($link, 'this is not a picture', 'fake.jpg')->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('link_state', 'open');

    // Added by mistake and taken back.
    $wrong = ($this->drop)($link, $this->png(), 'wrong.png', 'image/png')->assertOk()->assertJsonPath('status', 'ready');
    ($this->page)($link, 'DELETE', '/files/'.$wrong->json('id'))->assertNoContent();
    ($this->page)($link, 'GET', '/files/'.$wrong->json('id'))->assertNotFound();

    ($this->drop)($link, $this->jpeg(), 'one.jpg')->assertOk()->assertJsonPath('link_state', 'open');
    ($this->drop)($link, $this->jpeg(400, 300), 'two.jpg')->assertOk()->assertJsonPath('link_state', 'completed');

    ($this->page)($link, 'POST', '/files', ['filename' => 'three.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100])
        ->assertStatus(410)->assertJsonPath('code', 'upload_link_completed');

    // A file of the workspace that did not come through this link is not the link's to touch.
    $mine = Media::factory()->create(['team_id' => $this->team->id]);
    ($this->page)($link, 'GET', '/files/'.$this->mediaId($mine->id))->assertNotFound();
    ($this->page)($link, 'DELETE', '/files/'.$this->mediaId($mine->id))->assertNotFound();

    $this->api($this->key, 'GET', 'media/upload_links/'.$link['id'])
        ->assertOk()
        ->assertJsonPath('status', 'completed')
        ->assertJsonPath('media.*.filename', ['fake.jpg', 'one.jpg', 'two.jpg'])
        ->assertJsonPath('media.*.status', ['failed', 'ready', 'ready']);
});

it('holds the link to its number of files and bytes, to the kinds of the library and to the plan\'s storage', function () {
    $bytes = $this->jpeg();
    $link = ($this->link)(['max_files' => 1, 'max_total_bytes' => strlen($bytes) + 10]);
    $start = fn (array $link, array $file) => ($this->page)($link, 'POST', '/files', ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100, ...$file]);

    // The library's own checks.
    $start($link, ['filename' => 'run.exe', 'content_type' => 'application/x-msdownload'])->assertUnprocessable()->assertJsonValidationErrors('content_type');
    $start($link, ['size_bytes' => 10 * 1024 ** 3])->assertUnprocessable()->assertJsonValidationErrors('size_bytes');

    // More bytes than the link takes in all.
    $start($link, ['size_bytes' => strlen($bytes) + 11])->assertUnprocessable()->assertJsonValidationErrors('size_bytes');

    // One file: a second one is refused even while the first is still on its way.
    $start($link, ['size_bytes' => strlen($bytes)])->assertCreated();
    $start($link, ['size_bytes' => 5])->assertUnprocessable()->assertJsonValidationErrors('filename');

    // The plan's storage is the workspace's, link or no link: 1 GB allowed, and it is full.
    ($this->overrides)([Limit::MediaStorage->value => 1]);
    Media::factory()->create(['team_id' => $this->team->id, 'size_bytes' => 1024 ** 3]);

    $second = ($this->link)();
    $start($second, ['size_bytes' => 1000])
        ->assertStatus(402)
        ->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('limit', 'media_storage_bytes');

    expect(Media::query()->where('status', MediaStatus::AwaitingUpload->value)->count())->toBe(1);
});

it('stops working when it runs out, when its key is revoked and when its member may no longer upload', function () {
    $file = ['filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100];

    // Out of time. A file that was started in time may still finish; no new one starts.
    $link = ($this->link)(['expires_in_minutes' => 5]);
    $bytes = $this->jpeg();
    $session = ($this->page)($link, 'POST', '/files', ['filename' => 'slow.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes)])->assertCreated();

    $this->travel(6)->minutes();

    ($this->page)($link, 'POST', '/files', $file)->assertStatus(410)->assertJsonPath('code', 'upload_link_expired');
    ($this->page)($link, 'POST', "/files/{$session->json('id')}/complete", ['parts' => $this->putParts($session, $bytes)])->assertOk()->assertJsonPath('status', 'ready');
    $this->get($link['url'])->assertOk()->assertInertia(fn ($page) => $page->where('link.state', 'expired'));
    $this->api($this->key, 'GET', 'media/upload_links/'.$link['id'])->assertOk()->assertJsonPath('status', 'expired')->assertJsonCount(1, 'media');

    // The key is revoked: its links die with it.
    $link = ($this->link)();
    ApiKey::query()->where('token_hash', ApiKey::hash($this->key))->update(['revoked_at' => now()]);

    ($this->page)($link, 'POST', '/files', $file)->assertStatus(410)->assertJsonPath('code', 'upload_link_revoked');
    $this->get($link['url'])->assertOk()->assertInertia(fn ($page) => $page->where('link.state', 'revoked'));

    // The member behind the key is made a viewer, who cannot upload.
    $editor = $this->member($this->team, TeamRole::Editor);
    $link = ($this->link)([], $this->apiKey($editor, $this->team));

    ($this->page)($link, 'POST', '/files', $file)->assertCreated();
    $this->team->memberships()->where('user_id', $editor->id)->update(['role' => TeamRole::Viewer->value]);
    ($this->page)($link, 'POST', '/files', $file)->assertStatus(410)->assertJsonPath('code', 'upload_link_revoked');

    // The plan loses the API.
    $link = ($this->link)([], $this->apiKey($this->user, $this->team));
    $this->allowApi($this->team->refresh(), enabled: false);
    ($this->page)($link, 'POST', '/files', $file)->assertStatus(410)->assertJsonPath('code', 'upload_link_revoked');
});

it('makes test files for a test key, and keeps test and live links apart', function () {
    $test = $this->apiKey($this->user, $this->team, live: false);
    $link = ($this->link)([], $test);

    expect(UploadLink::query()->sole()->livemode)->toBeFalse();

    ($this->drop)($link, $this->jpeg())->assertOk()->assertJsonPath('status', 'ready');

    expect(Media::query()->sole()->livemode)->toBeFalse();

    $this->api($test, 'GET', 'media/upload_links/'.$link['id'])->assertOk()->assertJsonPath('livemode', false)->assertJsonCount(1, 'media');
    $this->api($this->key, 'GET', 'media/upload_links/'.$link['id'])->assertNotFound()->assertJsonPath('resource', 'upload_link');
});

it('asks for the media scopes and a role that uploads, and never shows another workspace\'s link', function () {
    $link = ($this->link)();

    $this->api($this->apiKey($this->user, $this->team, [ApiScope::MediaRead]), 'POST', 'media/upload_links')
        ->assertForbidden()->assertJsonPath('code', 'insufficient_scope')->assertJsonPath('required_scope', 'media:write');
    $this->api($this->apiKey($this->user, $this->team, [ApiScope::MediaWrite]), 'GET', 'media/upload_links/'.$link['id'])
        ->assertForbidden()->assertJsonPath('required_scope', 'media:read');
    $this->api($this->apiKey($this->member($this->team, TeamRole::Viewer), $this->team), 'POST', 'media/upload_links')
        ->assertForbidden()->assertJsonPath('code', 'role_forbidden');

    [$stranger, $other] = $this->apiWorkspace();
    $this->api($this->apiKey($stranger, $other), 'GET', 'media/upload_links/'.$link['id'])->assertNotFound();
    $this->api($this->key, 'GET', 'media/upload_links/'.$this->mediaId(UploadLink::query()->sole()->id))->assertNotFound();

    expect(UploadLink::query()->count())->toBe(1);
});

it('no longer deletes finished files once the link ran out or its key is revoked', function () {
    // Out of time: a finished file stays, an upload still on its way may be stopped.
    $link = ($this->link)(['max_files' => 3, 'expires_in_minutes' => 5]);
    $done = ($this->drop)($link, $this->jpeg(), 'keep.jpg')->assertOk();
    $bytes = $this->jpeg();
    $open = ($this->page)($link, 'POST', '/files', ['filename' => 'slow.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes)])->assertCreated();

    $this->travel(6)->minutes();

    ($this->page)($link, 'DELETE', '/files/'.$done->json('id'))->assertStatus(410)->assertJsonPath('code', 'upload_link_expired');
    ($this->page)($link, 'DELETE', '/files/'.$open->json('id'))->assertNoContent();

    expect(Media::query()->where('original_name', 'keep.jpg')->exists())->toBeTrue();

    // The key is revoked: the link takes nothing back either.
    $this->travelBack();
    $link = ($this->link)(['max_files' => 3]);
    $done = ($this->drop)($link, $this->jpeg(), 'stay.jpg')->assertOk();
    ApiKey::query()->where('token_hash', ApiKey::hash($this->key))->update(['revoked_at' => now()]);

    ($this->page)($link, 'DELETE', '/files/'.$done->json('id'))->assertStatus(410)->assertJsonPath('code', 'upload_link_revoked');

    expect(Media::query()->where('original_name', 'stay.jpg')->exists())->toBeTrue();
});
