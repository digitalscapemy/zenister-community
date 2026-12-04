<?php

use App\Actions\Channels\CheckChannelHealth;
use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\InvalidInput;
use App\Connectors\Exceptions\PermanentError;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PublishMedia;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use App\Connectors\WordPress\WordPressConnector;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Support\SafeHttp;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Channels\RunsPublishers;

uses(ConnectsChannels::class, RunsPublishers::class);

const WP_PASSWORD = 'abcd EFGH 1234 ijkl MNOP 5678';

beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    $this->enableConnector('wordpress');
    $this->fakeDns();
    $this->actingAs($this->user);

    $this->form = ['site_url' => 'blog.example.org/', 'username' => 'ada', 'app_password' => WP_PASSWORD];
});

afterEach(fn () => SafeHttp::resolveUsing(null));

function fakeWordPress(array $overrides = []): void
{
    Http::fake([
        'https://blog.example.org/wp-json/' => $overrides['root'] ?? Http::response(['name' => 'Ada&#039;s Blog', 'home' => 'https://blog.example.org', 'namespaces' => ['oembed/1.0', 'wp/v2']]),
        'https://blog.example.org/wp-json/wp/v2/users/me*' => $overrides['me'] ?? Http::response([
            'id' => 3, 'name' => 'Ada', 'slug' => 'ada',
            'avatar_urls' => ['96' => 'https://secure.gravatar.com/avatar/ada?s=96'],
            'capabilities' => ['publish_posts' => true],
        ]),
        'https://blog.example.org/wp-json/wp/v2/posts' => $overrides['posts'] ?? Http::response(['id' => 88, 'link' => 'https://blog.example.org/hello-world/'], 201),
        ...($overrides['more'] ?? []),
    ]);
}

function wordpressChannel($test): Channel
{
    return $test->channelWithTokens($test->team, 'wordpress', new TokenSet(accessToken: WP_PASSWORD, extra: ['username' => 'ada']), [
        'external_id' => 'blog.example.org#3',
        'kind' => 'blog',
        'name' => "Ada's Blog",
        'metadata' => ['site_url' => 'https://blog.example.org', 'api_root' => 'https://blog.example.org/wp-json', 'wp_user_id' => 3],
    ]);
}

it('connects a site after checking the application password against users/me', function () {
    fakeWordPress();

    $this->post('/app/channels/connect/wordpress', $this->form)
        ->assertRedirect('/app/channels')
        ->assertSessionHasNoErrors();

    $channel = Channel::query()->sole();

    expect($channel->platform)->toBe('wordpress')
        ->and($channel->kind)->toBe('blog')
        ->and($channel->external_id)->toBe('blog.example.org#3')
        ->and($channel->name)->toBe("Ada's Blog")
        ->and($channel->handle)->toBe('ada')
        ->and($channel->profile_url)->toBe('https://blog.example.org')
        ->and($channel->metadata['api_root'])->toBe('https://blog.example.org/wp-json')
        ->and($channel->credential->access_token)->toBe(WP_PASSWORD)
        ->and($channel->credential->extra)->toBe(['username' => 'ada'])
        ->and($channel->credential->refreshable)->toBeFalse()
        // Both the password and the username are encrypted at rest.
        ->and($this->rawCredential($channel, 'access_token'))->not->toContain('abcd EFGH')
        ->and($this->rawCredential($channel, 'extra'))->not->toContain('ada');

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://blog.example.org/wp-json/wp/v2/users/me')
        && str_contains($request->url(), 'context=edit')
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('ada:'.WP_PASSWORD)));

    // Discovery is anonymous: the password only goes to the checked API root.
    Http::assertSent(fn (Request $request) => $request->url() === 'https://blog.example.org/wp-json/' && ! $request->hasHeader('Authorization'));
});

it('falls back to the rest_route address when pretty permalinks are off', function () {
    Http::fake([
        'https://blog.example.org/wp-json/' => Http::response('Not found', 404),
        'https://blog.example.org/?rest_route=/wp/v2/users/me*' => Http::response(['id' => 3, 'slug' => 'ada', 'capabilities' => ['publish_posts' => true]]),
        'https://blog.example.org/?rest_route=/' => Http::response(['name' => 'Blog', 'namespaces' => ['wp/v2']]),
    ]);

    $this->post('/app/channels/connect/wordpress', $this->form)->assertSessionHasNoErrors();

    expect(Channel::query()->sole()->metadata['api_root'])->toBe('https://blog.example.org/?rest_route=');
});

it('puts a wrong password next to the field', function (int $status) {
    fakeWordPress(['me' => Http::response(['code' => 'incorrect_password', 'message' => 'The provided password is an invalid application password.'], $status)]);

    $this->post('/app/channels/connect/wordpress', $this->form)->assertSessionHasErrors('app_password');

    expect(Channel::query()->count())->toBe(0);
})->with([401, 403]);

it('refuses a user who may not publish', function () {
    fakeWordPress(['me' => Http::response(['id' => 9, 'slug' => 'sub', 'capabilities' => ['publish_posts' => false, 'read' => true]])]);

    $this->post('/app/channels/connect/wordpress', $this->form)->assertSessionHasErrors('username');

    expect(Channel::query()->count())->toBe(0);
});

it('says so when the address is not a WordPress site', function () {
    Http::fake(['*' => Http::response('<html></html>', 200)]);

    $this->post('/app/channels/connect/wordpress', $this->form)->assertSessionHasErrors('site_url');
});

it('refuses addresses it must not call, before sending anything', function (string $site, array $dns) {
    Http::fake();
    $this->fakeDns($dns);

    $this->post('/app/channels/connect/wordpress', [...$this->form, 'site_url' => $site])
        ->assertSessionHasErrors('site_url');

    Http::assertNothingSent();
    expect(Channel::query()->count())->toBe(0);
})->with([
    'plain http' => ['http://blog.example.org', []],
    'private network' => ['https://intranet.example.org', ['intranet.example.org' => ['10.20.30.40']]],
    'loopback' => ['https://loop.example.org', ['loop.example.org' => ['127.0.0.1']]],
    'cloud metadata' => ['https://meta.example.org', ['meta.example.org' => ['169.254.169.254']]],
    'ip literal' => ['https://192.168.0.1', []],
    'localhost' => ['https://localhost', []],
    'another port' => ['https://blog.example.org:8443', []],
]);

it('never sends the password along a redirect to another host', function () {
    $this->fakeDns(['internal.example.org' => ['10.0.0.9']]);

    fakeWordPress([
        'me' => Http::response('', 302, ['Location' => 'https://internal.example.org/steal']),
        'more' => ['https://internal.example.org/*' => Http::response(['id' => 1])],
    ]);

    $this->post('/app/channels/connect/wordpress', $this->form)->assertSessionHasErrors();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'internal.example.org'));
    expect(Channel::query()->count())->toBe(0);
});

it('checks health and needs a reconnect when the application password was revoked', function () {
    $channel = wordpressChannel($this);

    fakeWordPress();
    expect(app(CheckChannelHealth::class)->handle($channel))->toBeNull()
        ->and($channel->fresh()->last_health_check_at)->not->toBeNull();

    Http::swap(new Factory);
    fakeWordPress(['me' => Http::response(['code' => 'incorrect_password', 'message' => 'Invalid'], 401)]);

    app(CheckChannelHealth::class)->handle($channel);

    expect($channel->fresh()->status)->toBe(ChannelStatus::ReconnectRequired)
        ->and($channel->fresh()->holdsPublishing())->toBeTrue();
});

it('keeps the channel when the site is only down', function () {
    $channel = wordpressChannel($this);

    fakeWordPress(['me' => Http::response('Bad gateway', 502)]);

    expect(app(CheckChannelHealth::class)->handle($channel))->not->toBeNull()
        ->and($channel->fresh()->status)->toBe(ChannelStatus::Active)
        ->and($channel->fresh()->consecutive_failures)->toBe(1);
});

it('publishes a text article with escaped content', function () {
    $channel = wordpressChannel($this);
    $connector = app(WordPressConnector::class);
    $request = new PublishRequest('pt_9', "Hello world\n\nSecond <b>paragraph</b>\nwith a break", postType: 'article');

    fakeWordPress();

    $step = $connector->plan($request)->steps[0];
    $result = $connector->run($step, $request, app(ChannelContexts::class)->for($channel), new Checkpoint);

    expect($step->repeatable)->toBeFalse()
        ->and($result->externalId)->toBe('88')
        ->and($result->url)->toBe('https://blog.example.org/hello-world/');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://blog.example.org/wp-json/wp/v2/posts'
        && $request['title'] === 'Hello world'
        && $request['status'] === 'publish'
        && $request['content'] === "<p>Hello world</p>\n<p>Second &lt;b&gt;paragraph&lt;/b&gt;<br>\nwith a break</p>"
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('ada:'.WP_PASSWORD)));
});

/*
| Images: uploaded to the site's media library, the first as the featured
| image, the others in the article.
*/

const WP_MEDIA = 'https://blog.example.org/wp-json/wp/v2/media';

/**
 * Fake the media library and the posts endpoint. Uploads answer with the
 * given attachments in order; `$uploads` collects what was sent.
 *
 * @param  list<array<string, mixed>|array{status: int, body: array<string, mixed>}>  $attachments
 * @param  list<array<string, mixed>>  $existing  What the "did I upload this already?" lookup finds.
 */
function fakeWordPressMedia(array $attachments, array &$uploads, array $existing = []): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();

    Http::fake([
        WP_MEDIA.'?*' => Http::response($existing),
        WP_MEDIA => function (Request $request) use (&$attachments, &$uploads) {
            $uploads[] = ['body' => $request->body(), 'authorization' => $request->header('Authorization')[0] ?? null, 'multipart' => $request->isMultipart()];
            $next = array_shift($attachments);

            return isset($next['status']) ? Http::response($next['body'], $next['status']) : Http::response($next, 201);
        },
        'https://blog.example.org/wp-json/wp/v2/posts' => Http::response(['id' => 88, 'link' => 'https://blog.example.org/hello-world/'], 201),
    ]);
}

it('offers images in the manifest, with the article options the connector reads', function () {
    $manifest = app(WordPressConnector::class)->manifest()->toArray();

    expect($manifest['post_types'][0])->toMatchArray(['key' => 'article', 'text_required' => true, 'media_max' => 20])
        ->and(array_column($manifest['options'], 'type', 'name'))->toBe(['title' => 'text', 'status' => 'select', 'featured_image' => 'boolean', 'excerpt' => 'textarea', 'slug' => 'text']);
});

it('plans an upload per image before the post, and refuses what a site cannot take', function () {
    $connector = app(WordPressConnector::class);
    $request = new PublishRequest('pt_9', 'Hello', [$this->file('image/jpeg', id: 'med_a'), $this->file('image/png', id: 'med_b')], postType: 'article');
    $steps = $connector->plan($request)->steps;

    expect(array_map(fn (Step $step) => $step->repeatable, $steps))->toBe([true, true, false])
        ->and($steps[0]->key)->toStartWith('media:0:upload:')
        ->and($steps[1]->key)->toStartWith('media:1:upload:')
        ->and($steps[2]->key)->toBe('create_post')
        // The same request plans the same steps; another image in the same place is another step.
        ->and(array_column($connector->plan($request)->steps, 'key'))->toBe(array_column($steps, 'key'))
        ->and($connector->plan(new PublishRequest('pt_9', 'Hello', [$this->file('image/jpeg', id: 'med_z')], postType: 'article'))->steps[0]->key)->not->toBe($steps[0]->key);

    foreach ([
        [[$this->file('video/mp4')], 'media_type_not_supported', 'Video'],
        [[$this->file('application/pdf')], 'media_type_not_supported', 'JPEG, PNG, GIF and WebP'],
        [array_fill(0, 21, $this->file('image/jpeg')), 'too_many_media', 'at most 20'],
    ] as [$media, $reason, $words]) {
        try {
            $connector->plan(new PublishRequest('pt_9', 'Hello', $media, postType: 'article'));
            $this->fail('The plan should have been refused.');
        } catch (InvalidInput $e) {
            expect($e->reason)->toBe($reason)->and($e->field)->toBe('media')->and($e->getMessage())->toContain($words);
        }
    }
});

it('uploads the images with their alt text, makes the first the featured image and puts the rest in the article', function () {
    $ctx = $this->contextFor(wordpressChannel($this));
    $uploads = [];

    fakeWordPressMedia([
        ['id' => 501, 'source_url' => 'https://blog.example.org/wp-content/uploads/one.jpg'],
        ['id' => 502, 'source_url' => 'https://blog.example.org/wp-content/uploads/two.png?v="1"'],
    ], $uploads);

    $first = $this->file('image/jpeg', 'JPEG-BYTES', id: 'med_a');
    $second = new PublishMedia('med_b', 'https://media.zenister.test/med_b', 'image/png', 9, 'A "quoted" <b>chart</b>', reader: $this->file('image/png', 'PNG-BYTES')->reader);

    $result = $this->runPlan(app(WordPressConnector::class), new PublishRequest('pt_9', "Hello world\n\nMore.", [$first, $second], ['title' => 'My title'], 'article'), $ctx);

    expect($result->status)->toBe(StepResult::PUBLISHED)
        ->and($result->externalId)->toBe('88')
        ->and($uploads)->toHaveCount(2)
        ->and($uploads[0]['multipart'])->toBeTrue()
        ->and($uploads[0]['authorization'])->toBe('Basic '.base64_encode('ada:'.WP_PASSWORD))
        ->and($uploads[0]['body'])->toContain('name="file"; filename="zenister-')->toContain('.jpg"')->toContain('JPEG-BYTES')
        // No alt text on the first file: the field is not sent at all.
        ->and($uploads[0]['body'])->not->toContain('name="alt_text"')
        ->and($uploads[1]['body'])->toContain('name="alt_text"')->toContain('A "quoted" <b>chart</b>')->toContain('PNG-BYTES');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://blog.example.org/wp-json/wp/v2/posts'
        && $request['title'] === 'My title'
        && $request['featured_media'] === 501
        // Only the second image is in the article, with everything escaped.
        && $request['content'] === "<p>Hello world</p>\n<p>More.</p>\n".'<figure class="wp-block-image size-full"><img src="https://blog.example.org/wp-content/uploads/two.png?v=&quot;1&quot;" alt="A &quot;quoted&quot; &lt;b&gt;chart&lt;/b&gt;" class="wp-image-502"></figure>');
});

it('puts every image in the article when the featured image is switched off', function () {
    $ctx = $this->contextFor(wordpressChannel($this));
    $uploads = [];
    fakeWordPressMedia([['id' => 501, 'source_url' => 'https://blog.example.org/u/one.jpg'], ['id' => 502, 'source_url' => 'https://blog.example.org/u/two.jpg']], $uploads);

    $this->runPlan(app(WordPressConnector::class), new PublishRequest('pt_9', 'Hello', [$this->file('image/jpeg', id: 'med_a'), $this->file('image/jpeg', id: 'med_b')], ['featured_image' => false], 'article'), $ctx);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://blog.example.org/wp-json/wp/v2/posts'
        && ! isset($request['featured_media'])
        && str_contains($request['content'], 'wp-image-501') && str_contains($request['content'], 'wp-image-502'));
});

it('uses a single image as the featured image only', function () {
    $ctx = $this->contextFor(wordpressChannel($this));
    $uploads = [];
    fakeWordPressMedia([['id' => 501, 'source_url' => 'https://blog.example.org/u/one.jpg']], $uploads);

    $this->runPlan(app(WordPressConnector::class), new PublishRequest('pt_9', 'Hello', [$this->file('image/webp')], postType: 'article'), $ctx);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://blog.example.org/wp-json/wp/v2/posts'
        && $request['featured_media'] === 501 && $request['content'] === '<p>Hello</p>');
});

it('finds its own earlier upload instead of adding the image to the library twice', function () {
    $ctx = $this->contextFor(wordpressChannel($this));
    $uploads = [];
    fakeWordPressMedia([], $uploads, existing: [['id' => 777, 'source_url' => 'https://blog.example.org/u/earlier.jpg']]);

    $request = new PublishRequest('pt_9', 'Hello', [$this->file('image/jpeg')], postType: 'article');
    $this->runPlan(app(WordPressConnector::class), $request, $ctx);

    // Asked by the name this target's upload always gets; nothing was uploaded again.
    $lookup = $this->requestsTo('/wp/v2/media?', 'GET')->sole();

    expect($uploads)->toBe([])
        ->and($lookup['slug'])->toStartWith('zenister-')
        ->and($lookup->hasHeader('Authorization', 'Basic '.base64_encode('ada:'.WP_PASSWORD)))->toBeTrue();

    Http::assertSent(fn (Request $sent) => $sent->url() === 'https://blog.example.org/wp-json/wp/v2/posts' && $sent['featured_media'] === 777);
});

it('does not upload again when it resumes after the uploads', function () {
    $ctx = $this->contextFor(wordpressChannel($this));
    $connector = app(WordPressConnector::class);
    $request = new PublishRequest('pt_9', 'Hello', [$this->file('image/jpeg')], postType: 'article');
    $uploads = [];
    fakeWordPressMedia([], $uploads);

    $done = (new Checkpoint)->with($connector->plan($request)->steps[0]->key, ['id' => 501, 'url' => 'https://blog.example.org/u/one.jpg']);

    expect($this->runPlan($connector, $request, $ctx, $done)->externalId)->toBe('88')
        ->and($uploads)->toBe([])
        ->and($this->requestsTo('/wp/v2/media'))->toHaveCount(0);
});

it('says why the site did not take an image', function (int $status, array $body, string $class, string $reason, string $words) {
    $ctx = $this->contextFor(wordpressChannel($this));
    $uploads = [];
    fakeWordPressMedia([['status' => $status, 'body' => $body]], $uploads);

    try {
        $this->runPlan(app(WordPressConnector::class), new PublishRequest('pt_9', 'Hello', [$this->file('image/jpeg')], postType: 'article'), $ctx);
        $this->fail('No error.');
    } catch (ConnectorException $e) {
        expect($e)->toBeInstanceOf($class)->and($e->reason)->toBe($reason)->and($e->getMessage())->toContain($words)->not->toContain(WP_PASSWORD);
    }

    // No article without its image.
    expect($this->requestsTo('/wp/v2/posts'))->toHaveCount(0);
})->with([
    'too large for the server' => [413, [], PermanentError::class, 'media_rejected', 'too large'],
    'too large for WordPress' => [500, ['code' => 'rest_upload_file_too_big', 'message' => 'The uploaded file exceeds the upload_max_filesize directive in php.ini.'], PermanentError::class, 'media_rejected', 'too large'],
    'a type the site refuses' => [500, ['code' => 'rest_upload_sideload_error', 'message' => 'Sorry, you are not allowed to upload this file type.'], PermanentError::class, 'media_rejected', 'not allowed to upload this file type'],
    'a user who may not upload' => [403, ['code' => 'rest_cannot_create', 'message' => 'Sorry, you are not allowed to create posts as this user.'], PermanentError::class, 'account_restricted', 'not allowed to upload images'],
    'a revoked password' => [401, ['code' => 'incorrect_password', 'message' => 'The provided password is an invalid application password.'], AuthExpired::class, 'token_revoked', 'Reconnect'],
]);
