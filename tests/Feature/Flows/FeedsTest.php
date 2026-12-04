<?php

use App\Actions\Flows\CreateSource;
use App\Actions\Flows\DeleteSource;
use App\Actions\Flows\PollSource;
use App\Enums\TeamRole;
use App\Flows\Feeds\FeedParser;
use App\Flows\Feeds\FeedProblem;
use App\Models\Post;
use App\Models\Source;
use App\Models\SourceItem;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Flows\Support\BuildsFlows;
use Tests\Feature\Flows\Support\Feed;

uses(BuildsFlows::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team);
});

/** A draft-making flow on the feed, so new items leave a trace. */
function draftFlow($test, Source $source)
{
    return $test->flow($test->user, $test->team, ['type' => 'source_item_found', 'config' => ['source_id' => $source->id]], [[
        'type' => 'create_post',
        'config' => ['mode' => 'draft', 'channel_ids' => [$test->channel->id], 'text_template' => '{{item.title}} {{item.link}}'],
    ]]);
}

it('reads RSS 2.0 into plain items', function () {
    $feed = (new FeedParser)->parse(Feed::rss([[
        'guid' => 'a-1',
        'title' => 'Hello & welcome',
        'link' => '/posts/hello',
        'description' => '<p>First <b>post</b>.</p><img src="https://cdn.acme.io/a.jpg">',
        'pubDate' => 'Tue, 17 Nov 2026 10:00:00 +0000',
        'author' => 'Ada',
    ]]), 'https://blog.acme.io/feed.xml');

    expect($feed['title'])->toBe('Acme blog')
        ->and($feed['site_url'])->toBe('https://blog.acme.io/')
        ->and($feed['items'])->toHaveCount(1)
        ->and($feed['items'][0]['guid'])->toBe('a-1')
        ->and($feed['items'][0]['title'])->toBe('Hello & welcome')
        ->and($feed['items'][0]['url'])->toBe('https://blog.acme.io/posts/hello')
        ->and($feed['items'][0]['summary'])->toBe('First post.')
        ->and($feed['items'][0]['author'])->toBe('Ada')
        ->and($feed['items'][0]['image_url'])->toBe('https://cdn.acme.io/a.jpg')
        ->and($feed['items'][0]['published_at']->toIso8601String())->toBe('2026-11-17T10:00:00+00:00');
});

it('reads Atom', function () {
    $xml = <<<'XML'
    <?xml version="1.0" encoding="utf-8"?>
    <feed xmlns="http://www.w3.org/2005/Atom">
      <title>Acme notes</title>
      <link rel="self" href="https://acme.io/atom.xml"/>
      <link rel="alternate" href="https://acme.io/"/>
      <entry>
        <id>tag:acme.io,2026:1</id>
        <title>Atom entry</title>
        <link rel="alternate" href="https://acme.io/notes/1"/>
        <link rel="enclosure" type="image/png" href="https://acme.io/1.png"/>
        <updated>2026-11-17T08:00:00Z</updated>
        <author><name>Grace</name></author>
        <summary type="html">&lt;p&gt;Short text&lt;/p&gt;</summary>
      </entry>
    </feed>
    XML;

    $feed = (new FeedParser)->parse($xml, 'https://acme.io/atom.xml');

    expect($feed['title'])->toBe('Acme notes')
        ->and($feed['site_url'])->toBe('https://acme.io/')
        ->and($feed['items'][0])->toMatchArray([
            'guid' => 'tag:acme.io,2026:1',
            'title' => 'Atom entry',
            'url' => 'https://acme.io/notes/1',
            'summary' => 'Short text',
            'author' => 'Grace',
            'image_url' => 'https://acme.io/1.png',
        ]);
});

it('refuses a document that declares entities, and anything that is not a feed', function (string $body) {
    expect(fn () => (new FeedParser)->parse($body, 'https://acme.io/feed'))->toThrow(FeedProblem::class);
})->with([
    'external entity' => ['<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss><channel><title>&xxe;</title></channel></rss>'],
    'entity expansion' => ['<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;&a;">]><rss><channel><title>&b;</title></channel></rss>'],
    'html page' => ['<!doctype html><html><body><p>Hello</p></body></html>'],
    'empty' => [''],
    'other xml' => ['<?xml version="1.0"?><note><to>You</to></note>'],
]);

it('adds a feed, names it after the feed and remembers what is in it without setting anything off', function () {
    $source = $this->source($this->user, $this->team, [
        ['guid' => 'old-1', 'title' => 'Old one'],
        ['guid' => 'old-2', 'title' => 'Old two'],
    ]);

    expect($source->title)->toBe('Acme blog')
        ->and($source->baselined_at)->not->toBeNull()
        ->and($source->next_poll_at->toIso8601String())->toBe(now()->addMinutes(15)->toIso8601String())
        ->and(SourceItem::query()->where('source_id', $source->id)->where('triggered', false)->count())->toBe(2)
        ->and(auditEntry('source.created')?->subject_id)->toBe($source->id);
});

it('refuses an address that is private, not https, already added, or not a feed', function () {
    $create = fn (string $url) => app(CreateSource::class)->handle($this->user, $this->team, ['url' => $url]);

    expect(fn () => $create('http://blog.acme.io/feed.xml'))->toThrow(ValidationException::class, 'https://');
    expect(fn () => $create('https://10.0.0.5/feed.xml'))->toThrow(ValidationException::class);

    $this->fakeDns(['intranet.acme.io' => ['10.0.0.5']]);
    expect(fn () => $create('https://intranet.acme.io/feed.xml'))->toThrow(ValidationException::class, 'private network');

    Http::fake(['https://page.acme.io/*' => Http::response('<html><body>Hi</body></html>')]);
    expect(fn () => $create('https://page.acme.io/feed'))->toThrow(ValidationException::class, 'RSS or Atom');

    $this->source($this->user, $this->team);
    expect(fn () => $create(Feed::URL))->toThrow(ValidationException::class, 'already');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '10.0.0.5') || str_contains($request->url(), 'intranet'));
});

it('does not follow a redirect to a private address', function () {
    $this->fakeDns(['internal.acme.io' => ['127.0.0.1']]);
    $this->serveRaw(Http::response('', 302, ['Location' => 'https://internal.acme.io/feed']));

    expect(fn () => app(CreateSource::class)->handle($this->user, $this->team, ['url' => Feed::URL]))
        ->toThrow(ValidationException::class, 'private network');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'internal.acme.io'));
});

it('lets only members who may manage flows add or remove a feed', function () {
    $viewer = $this->member($this->team, TeamRole::Contributor);
    $this->serveFeed([]);

    expect(fn () => app(CreateSource::class)->handle($viewer, $this->team, ['url' => Feed::URL]))->toThrow(AuthorizationException::class);

    $source = $this->source($this->user, $this->team);

    expect(fn () => app(DeleteSource::class)->handle($viewer, $source))->toThrow(AuthorizationException::class);
});

it('sets a flow off once for each new item, oldest first, and never again', function () {
    $source = $this->source($this->user, $this->team, [['guid' => 'old-1', 'title' => 'Old one']]);
    $flow = draftFlow($this, $source);

    $this->travel(20)->minutes();
    $this->serveFeed([
        ['guid' => 'new-2', 'title' => 'Second', 'pubDate' => now()->subMinute()->toRfc2822String()],
        ['guid' => 'new-1', 'title' => 'First', 'pubDate' => now()->subMinutes(5)->toRfc2822String()],
        ['guid' => 'old-1', 'title' => 'Old one'],
    ]);

    $result = app(PollSource::class)->handle($source->fresh());

    expect($result)->toMatchArray(['ok' => true, 'new' => 2, 'triggered' => 2]);

    $posts = Post::query()->where('team_id', $this->team->id)->orderBy('created_at')->orderBy('id')->get();

    expect($posts)->toHaveCount(2)
        ->and($posts->pluck('body')->sort()->values()->all())->toBe(['First https://blog.acme.io/new-1', 'Second https://blog.acme.io/new-2'])
        ->and($posts->pluck('origin')->unique()->all())->toBe(['flow'])
        ->and($this->runs($flow))->toHaveCount(2)
        ->and($this->runs($flow)[0]->context['variables']['item.title'])->toBe('First');

    // The same feed again: nothing is new.
    $again = app(PollSource::class)->handle($source->fresh());

    expect($again)->toMatchArray(['ok' => true, 'new' => 0, 'triggered' => 0])
        ->and(Post::query()->where('team_id', $this->team->id)->count())->toBe(2)
        ->and($this->runs($flow))->toHaveCount(2);
});

it('never triggers for an item dated before the feed was added, however late it shows up', function () {
    $source = $this->source($this->user, $this->team);
    $flow = draftFlow($this, $source);

    $this->travel(1)->hours();
    $this->serveFeed([
        ['guid' => 'archive-1', 'title' => 'From the archive', 'pubDate' => 'Mon, 02 Nov 2026 10:00:00 +0000'],
        ['guid' => 'today-1', 'title' => 'Today', 'pubDate' => now()->subMinutes(2)->toRfc2822String()],
    ]);

    app(PollSource::class)->handle($source->fresh());

    expect($this->runs($flow))->toHaveCount(1)
        ->and($this->runs($flow)[0]->context['summary'])->toBe('New item: Today')
        ->and(SourceItem::query()->where('source_id', $source->id)->count())->toBe(2);
});

it('lets at most a handful of items from one check through', function () {
    config(['flows.sources.max_items_per_poll' => 3]);

    $source = $this->source($this->user, $this->team);
    $flow = draftFlow($this, $source);

    $this->travel(1)->hours();
    $this->serveFeed(array_map(fn (int $n) => ['guid' => "burst-{$n}", 'title' => "Burst {$n}"], range(1, 8)));

    $result = app(PollSource::class)->handle($source->fresh());

    expect($result)->toMatchArray(['new' => 8, 'triggered' => 3])
        ->and($this->runs($flow))->toHaveCount(3)
        ->and(SourceItem::query()->where('source_id', $source->id)->count())->toBe(8);
});

it('asks the feed only for what changed, and keeps going when nothing did', function () {
    $this->serveRaw(Http::sequence()
        ->push(Feed::rss([]), 200, ['ETag' => '"v1"', 'Last-Modified' => 'Tue, 17 Nov 2026 10:00:00 GMT'])
        ->push('', 304));

    $source = app(CreateSource::class)->handle($this->user, $this->team, ['url' => Feed::URL, 'interval_minutes' => 60]);

    expect($source->etag)->toBe('"v1"')->and($source->poll_interval_seconds)->toBe(3600);

    $this->travel(2)->hours();
    $result = app(PollSource::class)->handle($source->fresh());

    expect($result['ok'])->toBeTrue()
        ->and($source->fresh()->etag)->toBe('"v1"')
        ->and($source->fresh()->last_polled_at->toIso8601String())->toBe(now()->toIso8601String());

    Http::assertSent(fn (Request $request) => $request->hasHeader('If-None-Match', '"v1"') && $request->hasHeader('If-Modified-Since'));
});

it('backs off from a feed that cannot be read and shows it as failing after a few misses', function () {
    $source = $this->source($this->user, $this->team);

    $this->serveRaw(Http::response('Gone', 500));

    foreach (range(1, 3) as $try) {
        $result = app(PollSource::class)->handle($source->fresh());
    }

    $source->refresh();

    expect($result)->toMatchArray(['ok' => false, 'error' => 'The feed answered with an error (500).'])
        ->and($source->status)->toBe(Source::FAILING)
        ->and($source->failures)->toBe(3)
        ->and($source->next_poll_at->gt(now()->addHour()))->toBeTrue();

    // It comes back: the feed is healthy again.
    $this->serveFeed([]);
    app(PollSource::class)->handle($source);

    expect($source->fresh()->status)->toBe(Source::ACTIVE)->and($source->fresh()->failures)->toBe(0)->and($source->fresh()->last_error)->toBeNull();
});

it('polls only the feeds that are due, each claimed once', function () {
    $source = $this->source($this->user, $this->team);
    $flow = draftFlow($this, $source);

    $this->serveFeed([['guid' => 'n-1', 'title' => 'Fresh']]);

    $this->artisan('flows:poll-sources')->expectsOutputToContain('Checked 0 feed(s)')->assertSuccessful();

    $this->travel(16)->minutes();

    expect(app(PollSource::class)->claim($source->id))->toBeTrue()
        ->and(app(PollSource::class)->claim($source->id))->toBeFalse();

    Source::query()->whereKey($source->id)->update(['lease_expires_at' => null]);

    $this->artisan('flows:poll-sources')->expectsOutputToContain('Checked 1 feed(s), 1 new item(s)')->assertSuccessful();

    expect($this->runs($flow))->toHaveCount(1);
});

it('does not remove a feed a flow still listens to', function () {
    $source = $this->source($this->user, $this->team);
    $flow = draftFlow($this, $source);

    expect(fn () => app(DeleteSource::class)->handle($this->user, $source))->toThrow(ValidationException::class, 'Test flow');

    $flow->delete();
    app(DeleteSource::class)->handle($this->user, $source);

    expect(Source::query()->count())->toBe(0)
        ->and(SourceItem::query()->count())->toBe(0)
        ->and(auditEntry('source.deleted'))->not->toBeNull();
});
