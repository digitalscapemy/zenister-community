<?php

use App\Connectors\Contracts\InboxSource;
use App\Connectors\Contracts\InboxWebhooks;
use App\Connectors\Inbox\InboxAction;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxTarget;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Inbox\InboxSources;
use App\Models\Channel;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| The inbox half of each real connector, against `Http::fake`: what is asked
| of the platform, and what comes back as InboxItems. No request ever leaves
| the test.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    Http::preventStrayRequests();

    $this->source = fn (Channel $channel): InboxSource => app(InboxSources::class)->source($channel->platform);
    $this->ctx = fn (Channel $channel) => app(ChannelContexts::class)->for($channel);
    $this->since = CarbonImmutable::now()->subDays(7);
});

afterEach(fn () => SafeHttp::resolveUsing(null));

it('declares an inbox for exactly the platforms that have one', function () {
    $registry = app(ConnectorRegistry::class);
    $with = [];

    foreach ($registry->manifests() as $platform => $manifest) {
        $connector = $registry->get($platform);

        // The manifest and the contract say the same thing.
        expect($manifest->inbox !== null)->toBe($connector instanceof InboxSource, $platform);

        if ($manifest->inbox !== null) {
            $with[$platform] = array_keys($manifest->inbox->kinds);

            // A source that says it gets webhooks can read them.
            expect($manifest->inbox->webhook)->toBe($connector instanceof InboxWebhooks, $platform)
                ->and($manifest->toArray()['inbox']['kinds'])->toBe($manifest->inbox->kinds);
        }
    }

    expect($with)->toBe([
        'facebook' => ['comment', 'dm'],
        'instagram' => ['comment', 'dm'],
        'threads' => ['comment', 'mention'],
        'x' => ['comment', 'mention', 'dm'],
        'bluesky' => ['comment', 'mention'],
        'mastodon' => ['comment', 'dm', 'mention'],
        'telegram' => ['comment', 'mention'],
        'linkedin' => ['comment'],
        'youtube' => ['comment'],
        'google_business' => ['review'],
        'wordpress' => ['comment'],
    ]);
});

it('reads Facebook comments with their replies and the post they are on', function () {
    $page = $this->facebookPage($this->team);

    Http::fake(['graph.facebook.com/v27.0/111/feed*' => Http::response(['data' => [[
        'id' => '111_900', 'message' => 'Fresh sourdough today', 'permalink_url' => 'https://www.facebook.com/111/posts/900',
        'comments' => ['data' => [
            ['id' => '900_2', 'message' => 'We open at 7.', 'created_time' => now()->subHour()->toIso8601String(), 'from' => ['id' => '111', 'name' => 'Corner Bakery'], 'parent' => ['id' => '900_1']],
            ['id' => '900_1', 'message' => 'What time do you open?', 'created_time' => now()->subHours(2)->toIso8601String(), 'from' => ['id' => '555', 'name' => 'Siti Nur', 'picture' => ['data' => ['url' => 'https://cdn.example/siti.jpg']]], 'is_hidden' => false, 'user_likes' => true],
            ['id' => '900_0', 'message' => 'Too old', 'created_time' => now()->subDays(30)->toIso8601String(), 'from' => ['id' => '556', 'name' => 'Old']],
        ]],
    ]]])]);

    $items = ($this->source)($page)->inboxPull(($this->ctx)($page), InboxKind::Comment, $this->since)->items;

    expect($items)->toHaveCount(2)
        ->and($items[1]->externalId)->toBe('900_1')
        ->and($items[1]->threadExternalId)->toBe('900_1')
        ->and($items[1]->author->name)->toBe('Siti Nur')
        ->and($items[1]->author->avatarUrl)->toBe('https://cdn.example/siti.jpg')
        ->and($items[1]->fromSelf)->toBeFalse()
        ->and($items[1]->liked)->toBeTrue()
        ->and($items[1]->postExternalId)->toBe('111_900')
        ->and($items[1]->postExcerpt)->toBe('Fresh sourdough today')
        // The Page's own answer hangs under the comment it answers.
        ->and($items[0]->fromSelf)->toBeTrue()
        ->and($items[0]->threadExternalId)->toBe('900_1')
        ->and($items[0]->parentExternalId)->toBe('900_1');

    $request = $this->requestsTo('/111/feed')[0];

    expect($request->hasHeader('Authorization', 'Bearer page-token-111'))->toBeTrue()
        ->and($request->url())->not->toContain('page-token-111')
        ->and($request->data()['appsecret_proof'] ?? null)->toBe(hash_hmac('sha256', 'page-token-111', 'fb-secret-0123456789'));
});

it('reads Messenger conversations named after the person, and replies to them', function () {
    $page = $this->facebookPage($this->team);

    Http::fake([
        'graph.facebook.com/v27.0/111/conversations*' => Http::response(['data' => [[
            'id' => 't_1', 'updated_time' => now()->subMinutes(5)->toIso8601String(),
            'participants' => ['data' => [['id' => '7001', 'name' => 'Ravi'], ['id' => '111', 'name' => 'Corner Bakery']]],
            'messages' => ['data' => [
                ['id' => 'm_2', 'message' => 'Yes, until 6.', 'created_time' => now()->subMinutes(5)->toIso8601String(), 'from' => ['id' => '111']],
                ['id' => 'm_1', 'message' => 'Are you open today?', 'created_time' => now()->subMinutes(9)->toIso8601String(), 'from' => ['id' => '7001']],
            ]],
        ]]]),
        'graph.facebook.com/v27.0/111/messages' => Http::response(['recipient_id' => '7001', 'message_id' => 'm_3']),
    ]);

    $items = ($this->source)($page)->inboxPull(($this->ctx)($page), InboxKind::DirectMessage, $this->since)->items;

    expect($items)->toHaveCount(2)
        ->and($items[1]->threadExternalId)->toBe('7001')
        ->and($items[1]->author->name)->toBe('Ravi')
        ->and($items[0]->fromSelf)->toBeTrue()
        ->and($items[0]->participant->id)->toBe('7001');

    $sent = ($this->source)($page)->inboxReply(($this->ctx)($page), new InboxTarget(InboxKind::DirectMessage, '7001', participantId: '7001'), 'See you soon');

    expect($sent->externalId)->toBe('m_3')
        ->and($this->requestsTo('/111/messages', 'POST')[0]->data())->toMatchArray([
            'recipient' => ['id' => '7001'], 'messaging_type' => 'RESPONSE', 'message' => ['text' => 'See you soon'],
        ]);
});

it('answers, likes, hides and deletes a Facebook comment', function () {
    $page = $this->facebookPage($this->team);
    $source = ($this->source)($page);
    $comment = new InboxTarget(InboxKind::Comment, '900_1', '900_1');

    Http::fake([
        'graph.facebook.com/v27.0/900_1/comments' => Http::response(['id' => '900_9']),
        'graph.facebook.com/v27.0/900_1/likes*' => Http::response(['success' => true]),
        'graph.facebook.com/v27.0/900_1*' => Http::response(['success' => true]),
    ]);

    expect($source->inboxReply(($this->ctx)($page), $comment, 'Thank you!')->externalId)->toBe('900_9');

    $source->inboxAct(($this->ctx)($page), $comment, InboxAction::Like);
    $source->inboxAct(($this->ctx)($page), $comment, InboxAction::Unlike);
    $source->inboxAct(($this->ctx)($page), $comment, InboxAction::Hide);
    $source->inboxAct(($this->ctx)($page), $comment, InboxAction::Delete);

    expect($this->requestsTo('/900_1/comments', 'POST')[0]->data()['message'])->toBe('Thank you!')
        ->and($this->requestsTo('/900_1/likes', 'POST'))->toHaveCount(1)
        ->and($this->requestsTo('/900_1/likes', 'DELETE'))->toHaveCount(1)
        ->and(collect($this->requestsTo('/900_1', 'POST'))->first(fn ($request) => ($request->data()['is_hidden'] ?? null) === 'true'))->not->toBeNull()
        ->and(collect($this->requestsTo('/900_1', 'DELETE'))->filter(fn ($request) => ! str_contains($request->url(), '/likes')))->toHaveCount(1);
});

it('reads Instagram comments and direct messages, and answers both', function () {
    $account = $this->instagramAccount($this->team);
    $source = ($this->source)($account);

    Http::fake([
        'graph.instagram.com/v27.0/17841400000000001/media*' => Http::response(['data' => [[
            'id' => 'media-1', 'caption' => 'New menu this week', 'permalink' => 'https://www.instagram.com/p/abc/',
            'comments' => ['data' => [[
                'id' => 'c-1', 'text' => 'Looks great', 'timestamp' => now()->subHour()->toIso8601String(), 'from' => ['id' => '9001', 'username' => 'sitinur_'], 'hidden' => false,
                'replies' => ['data' => [['id' => 'c-2', 'text' => 'Thank you', 'timestamp' => now()->subMinutes(30)->toIso8601String(), 'from' => ['id' => '17841400000000001', 'username' => 'cornerbakery'], 'parent_id' => 'c-1']]],
            ]]],
        ]]]),
        'graph.instagram.com/v27.0/me/conversations*' => Http::response(['data' => [[
            'id' => 'conv-1', 'updated_time' => now()->subMinutes(3)->toIso8601String(),
            'participants' => ['data' => [['id' => '17841400000000001', 'username' => 'cornerbakery'], ['id' => '9002', 'username' => 'ravi.k']]],
            'messages' => ['data' => [['id' => 'ig-m-1', 'message' => 'Do you deliver?', 'created_time' => now()->subMinutes(3)->toIso8601String(), 'from' => ['id' => '9002', 'username' => 'ravi.k']]]],
        ]]]),
        'graph.instagram.com/v27.0/c-1/replies' => Http::response(['id' => 'c-3']),
        'graph.instagram.com/v27.0/me/messages' => Http::response(['recipient_id' => '9002', 'message_id' => 'ig-m-2']),
        'graph.instagram.com/v27.0/c-1*' => Http::response(['success' => true]),
    ]);

    $comments = $source->inboxPull(($this->ctx)($account), InboxKind::Comment, $this->since)->items;
    $messages = $source->inboxPull(($this->ctx)($account), InboxKind::DirectMessage, $this->since)->items;

    expect($comments)->toHaveCount(2)
        ->and($comments[0]->author->handle)->toBe('@sitinur_')
        ->and($comments[0]->threadExternalId)->toBe('c-1')
        ->and($comments[0]->postUrl)->toBe('https://www.instagram.com/p/abc/')
        ->and($comments[1]->fromSelf)->toBeTrue()
        ->and($comments[1]->threadExternalId)->toBe('c-1')
        ->and($messages)->toHaveCount(1)
        ->and($messages[0]->threadExternalId)->toBe('9002')
        ->and($messages[0]->fromSelf)->toBeFalse();

    expect($source->inboxReply(($this->ctx)($account), new InboxTarget(InboxKind::Comment, 'c-1', 'c-1'), 'Come by!')->externalId)->toBe('c-3')
        ->and($source->inboxReply(($this->ctx)($account), new InboxTarget(InboxKind::DirectMessage, '9002', participantId: '9002'), 'We do.')->externalId)->toBe('ig-m-2');

    $source->inboxAct(($this->ctx)($account), new InboxTarget(InboxKind::Comment, 'c-1', 'c-1'), InboxAction::Hide);

    expect(collect($this->requestsTo('/c-1', 'POST'))->first(fn ($request) => ($request->data()['hide'] ?? null) === 'true'))->not->toBeNull()
        ->and($this->requestsTo('/me/messages', 'POST')[0]->data()['recipient'])->toBe(['id' => '9002']);
});

it('reads YouTube comment threads, answers one and moderates', function () {
    $channel = $this->youtubeChannel($this->team);
    $source = ($this->source)($channel);

    Http::fake([
        'www.googleapis.com/youtube/v3/commentThreads*' => Http::response(['items' => [[
            'id' => 'thread-1',
            'snippet' => ['videoId' => 'vid-1', 'topLevelComment' => ['id' => 'thread-1', 'snippet' => [
                'textDisplay' => 'Great video', 'authorDisplayName' => '@viewer', 'authorChannelId' => ['value' => 'UCviewer'],
                'authorProfileImageUrl' => 'https://yt.example/a.jpg', 'publishedAt' => now()->subHours(3)->toIso8601String(),
            ]]],
            'replies' => ['comments' => [['id' => 'thread-1.r1', 'snippet' => [
                'textDisplay' => 'Thanks!', 'authorChannelId' => ['value' => 'UCchannel'], 'publishedAt' => now()->subHours(2)->toIso8601String(), 'parentId' => 'thread-1',
            ]]]],
        ]]]),
        'www.googleapis.com/youtube/v3/comments/setModerationStatus*' => Http::response('', 204),
        'www.googleapis.com/youtube/v3/comments*' => Http::response(['id' => 'thread-1.r2']),
    ]);

    $items = $source->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since)->items;

    expect($items)->toHaveCount(2)
        ->and($items[0]->threadExternalId)->toBe('thread-1')
        ->and($items[0]->author->name)->toBe('@viewer')
        ->and($items[0]->postExternalId)->toBe('vid-1')
        ->and($items[0]->postUrl)->toBe('https://www.youtube.com/watch?v=vid-1')
        ->and($items[1]->fromSelf)->toBeTrue()
        ->and($items[1]->parentExternalId)->toBe('thread-1');

    expect($this->requestsTo('/commentThreads')[0]->data())->toMatchArray(['allThreadsRelatedToChannelId' => 'UCchannel', 'order' => 'time']);

    expect($source->inboxReply(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, 'thread-1', 'thread-1'), 'Glad you liked it')->externalId)->toBe('thread-1.r2')
        ->and($this->requestsTo('/comments?part=snippet', 'POST')[0]->data())->toBe(['snippet' => ['parentId' => 'thread-1', 'textOriginal' => 'Glad you liked it']]);

    // Someone else's comment cannot be deleted, only rejected.
    $source->inboxAct(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, 'thread-1', 'thread-1'), InboxAction::Delete);
    $source->inboxAct(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, 'thread-1', 'thread-1'), InboxAction::Hide);

    $moderation = array_map(fn ($request) => $request->url(), $this->requestsTo('/setModerationStatus', 'POST'));

    expect($moderation)->toHaveCount(2)
        ->and($moderation[0])->toContain('moderationStatus=rejected')
        ->and($moderation[1])->toContain('moderationStatus=heldForReview');
});

it('reads Google Business reviews with the owner\'s answer and replies to a review', function () {
    $location = $this->googleLocation($this->team);
    $source = ($this->source)($location);

    Http::fake([
        'mybusiness.googleapis.com/v4/accounts/1/locations/222/reviews/rev-1/reply' => Http::response(['comment' => 'Thank you, Mei!', 'updateTime' => now()->toIso8601String()]),
        'mybusiness.googleapis.com/v4/accounts/1/locations/222/reviews*' => Http::response(['reviews' => [
            ['reviewId' => 'rev-1', 'name' => 'accounts/1/locations/222/reviews/rev-1', 'reviewer' => ['displayName' => 'Mei Ling', 'profilePhotoUrl' => 'https://g.example/mei.jpg'],
                'starRating' => 'FOUR', 'comment' => 'Lovely bread.', 'createTime' => now()->subDay()->toIso8601String(), 'updateTime' => now()->subDay()->toIso8601String()],
            ['reviewId' => 'rev-2', 'name' => 'accounts/1/locations/222/reviews/rev-2', 'reviewer' => ['displayName' => 'Hidden', 'isAnonymous' => true],
                'starRating' => 'ONE', 'createTime' => now()->subDays(2)->toIso8601String(), 'updateTime' => now()->subDays(2)->toIso8601String(),
                'reviewReply' => ['comment' => 'Sorry to hear that.', 'updateTime' => now()->subDay()->toIso8601String()]],
        ]]),
    ]);

    $items = $source->inboxPull(($this->ctx)($location), InboxKind::Review, $this->since)->items;

    expect($items)->toHaveCount(3)
        ->and($items[0]->rating)->toBe(4)
        ->and($items[0]->author->name)->toBe('Mei Ling')
        ->and($items[0]->threadExternalId)->toBe('rev-1')
        ->and($items[1]->rating)->toBe(1)
        ->and($items[1]->author->name)->toBe('A Google user')
        ->and($items[2]->externalId)->toBe('rev-2:reply')
        ->and($items[2]->fromSelf)->toBeTrue()
        ->and($items[2]->threadExternalId)->toBe('rev-2');

    $sent = $source->inboxReply(($this->ctx)($location), new InboxTarget(InboxKind::Review, 'rev-1', 'rev-1', threadMeta: ['name' => 'accounts/1/locations/222/reviews/rev-1']), 'Thank you, Mei!');

    expect($sent->externalId)->toBe('rev-1:reply')
        ->and($sent->replaces)->toBeTrue()
        ->and($this->requestsTo('/reviews/rev-1/reply', 'PUT')[0]->data())->toBe(['comment' => 'Thank you, Mei!']);
});

it('reads Bluesky replies and mentions, answers in the thread and likes', function () {
    $channel = $this->blueskyChannel($this->team);
    $source = ($this->source)($channel);
    $did = $channel->external_id;
    $ours = 'at://'.$did.'/app.bsky.feed.post/3kours';

    Http::fake([
        '*/xrpc/app.bsky.notification.listNotifications*' => Http::response(['notifications' => [
            ['uri' => 'at://did:plc:bob/app.bsky.feed.post/3kreply', 'cid' => 'cid-reply', 'reason' => 'reply', 'reasonSubject' => $ours,
                'author' => ['did' => 'did:plc:bob', 'handle' => 'bob.bsky.social', 'displayName' => 'Bob'],
                'record' => ['text' => 'Nice one', 'createdAt' => now()->subHour()->toIso8601String(), 'reply' => ['root' => ['uri' => $ours, 'cid' => 'cid-ours'], 'parent' => ['uri' => $ours, 'cid' => 'cid-ours']]],
                'indexedAt' => now()->subHour()->toIso8601String()],
            ['uri' => 'at://did:plc:eve/app.bsky.feed.post/3klike', 'cid' => 'cid-like', 'reason' => 'like', 'author' => ['did' => 'did:plc:eve', 'handle' => 'eve.bsky.social'], 'record' => [], 'indexedAt' => now()->toIso8601String()],
        ]]),
        '*/xrpc/com.atproto.repo.createRecord' => Http::sequence()
            ->push(['uri' => 'at://'.$did.'/app.bsky.feed.post/3kanswer', 'cid' => 'cid-answer'])
            ->push(['uri' => 'at://'.$did.'/app.bsky.feed.like/3kliked', 'cid' => 'cid-liked']),
        '*/xrpc/com.atproto.repo.deleteRecord' => Http::response([]),
    ]);

    $items = $source->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since)->items;

    expect($items)->toHaveCount(1)
        ->and($items[0]->kind)->toBe(InboxKind::Comment)
        ->and($items[0]->threadExternalId)->toBeNull()
        ->and($items[0]->parentExternalId)->toBe($ours)
        ->and($items[0]->author->handle)->toBe('@bob.bsky.social')
        ->and($items[0]->postExternalId)->toBe($ours)
        ->and($items[0]->url)->toBe('https://bsky.app/profile/bob.bsky.social/post/3kreply')
        ->and($items[0]->meta['root'])->toBe(['uri' => $ours, 'cid' => 'cid-ours'])
        ->and($this->requestsTo('listNotifications')[0]->url())->toContain('reasons=reply');

    $target = new InboxTarget(InboxKind::Comment, $items[0]->externalId, $items[0]->externalId, messageMeta: $items[0]->meta);
    $sent = $source->inboxReply(($this->ctx)($channel), $target, 'Thanks Bob');

    $record = $this->requestsTo('createRecord', 'POST')[0]->data();

    expect($sent->externalId)->toBe('at://'.$did.'/app.bsky.feed.post/3kanswer')
        ->and($record['collection'])->toBe('app.bsky.feed.post')
        ->and($record['record']['reply'])->toBe([
            'root' => ['uri' => $ours, 'cid' => 'cid-ours'],
            'parent' => ['uri' => 'at://did:plc:bob/app.bsky.feed.post/3kreply', 'cid' => 'cid-reply'],
        ]);

    $liked = $source->inboxAct(($this->ctx)($channel), $target, InboxAction::Like);

    expect($liked['like_uri'])->toBe('at://'.$did.'/app.bsky.feed.like/3kliked');

    $source->inboxAct(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, $target->threadExternalId, $target->messageExternalId, messageMeta: [...$items[0]->meta, ...$liked]), InboxAction::Unlike);

    expect($this->requestsTo('deleteRecord', 'POST')[0]->data())->toMatchArray(['collection' => 'app.bsky.feed.like', 'rkey' => '3kliked']);
});

it('tells Mastodon replies, mentions and private mentions apart and answers with the handle', function () {
    $channel = $this->mastodonChannel($this->team);
    $channel->forceFill(['metadata' => [...$channel->metadata, 'account_id' => '109']])->save();
    $source = ($this->source)($channel);

    $status = fn (string $id, array $extra = []) => ['id' => "n-{$id}", 'type' => 'mention', 'status' => [
        'id' => $id, 'content' => '<p>Hello <span>@ada</span><br>there &amp; you</p>', 'created_at' => now()->subHour()->toIso8601String(),
        'url' => "https://mastodon.example.org/@bob/{$id}", 'visibility' => 'public',
        'account' => ['id' => '77', 'acct' => 'bob@other.social', 'display_name' => 'Bob', 'avatar' => 'https://m.example/bob.png', 'url' => 'https://other.social/@bob'],
        ...$extra,
    ]];

    Http::fake([
        'mastodon.example.org/api/v1/notifications*' => Http::response([
            $status('503', ['visibility' => 'direct']),
            $status('502', ['in_reply_to_id' => '400', 'in_reply_to_account_id' => '109']),
            $status('501'),
        ]),
        'mastodon.example.org/api/v1/statuses' => Http::response(['id' => '600', 'url' => 'https://mastodon.example.org/@ada/600']),
        'mastodon.example.org/api/v1/statuses/502/favourite' => Http::response(['id' => '502']),
    ]);

    $comments = $source->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since);
    $mentions = $source->inboxPull(($this->ctx)($channel), InboxKind::Mention, $this->since);
    $direct = $source->inboxPull(($this->ctx)($channel), InboxKind::DirectMessage, $this->since);

    expect(array_map(fn ($item) => $item->externalId, $comments->items))->toBe(['502'])
        ->and(array_map(fn ($item) => $item->externalId, $mentions->items))->toBe(['501'])
        ->and(array_map(fn ($item) => $item->externalId, $direct->items))->toBe(['503'])
        ->and($comments->items[0]->body)->toBe("Hello @ada\nthere & you")
        ->and($comments->items[0]->parentExternalId)->toBe('400')
        ->and($comments->items[0]->author->handle)->toBe('@bob@other.social')
        // The next pull only asks for what is newer.
        ->and($comments->cursor)->toBe(['since_id' => 'n-503']);

    $source->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since, $comments->cursor);

    expect(last($this->requestsTo('/api/v1/notifications'))->url())->toContain('since_id=n-503');

    $target = new InboxTarget(InboxKind::DirectMessage, '503', '503', messageMeta: $direct->items[0]->meta);
    $sent = $source->inboxReply(($this->ctx)($channel), $target, 'Hi Bob');

    expect($sent->externalId)->toBe('600')
        ->and($this->requestsTo('/api/v1/statuses', 'POST')[0]->data())->toBe(['status' => '@bob@other.social Hi Bob', 'in_reply_to_id' => '503', 'visibility' => 'direct']);

    $source->inboxAct(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, '502', '502'), InboxAction::Like);

    expect($this->requestsTo('/statuses/502/favourite', 'POST'))->toHaveCount(1);
});

it('keeps only what is addressed to the bot in a Telegram group', function () {
    $channel = $this->telegramChannel($this->team);
    $channel->forceFill(['kind' => 'group'])->save();
    $source = ($this->source)($channel);

    $update = fn (array $message) => $source->parseWebhook(['bot_username' => 'ZenisterBot', 'message' => [
        'message_id' => 42, 'date' => now()->getTimestamp(), 'chat' => ['id' => -1001234567890, 'type' => 'supergroup', 'username' => 'adanews'],
        'from' => ['id' => 9, 'first_name' => 'Bob', 'username' => 'bob'], 'text' => 'Hello', ...$message,
    ]]);

    // Ordinary talk in the group is not ours to keep.
    expect($update([]))->toBe([])
        // A one-time connect code is for the connect flow.
        ->and($update(['text' => '@ZenisterBot ZEN-ABC234']))->toBe([])
        ->and($update(['from' => ['id' => 5, 'is_bot' => true, 'username' => 'ZenisterBot']]))->toBe([]);

    $reply = $update(['text' => 'When is the next one?', 'reply_to_message' => ['message_id' => 40, 'from' => ['id' => 1, 'is_bot' => true, 'username' => 'zenisterbot'], 'text' => 'Our weekly update']])[0];
    $mention = $update(['text' => 'hey @zenisterbot can you help'])[0];

    expect($reply->accountExternalId)->toBe('-1001234567890')
        ->and($reply->item->kind)->toBe(InboxKind::Comment)
        ->and($reply->item->externalId)->toBe('-1001234567890:42')
        ->and($reply->item->threadExternalId)->toBe('-1001234567890:40:9')
        ->and($reply->item->postExternalId)->toBe('-1001234567890:40')
        ->and($reply->item->postExcerpt)->toBe('Our weekly update')
        ->and($reply->item->author->handle)->toBe('@bob')
        ->and($mention->item->kind)->toBe(InboxKind::Mention)
        ->and($mention->item->threadExternalId)->toBe('-1001234567890:42');

    Http::fake(['api.telegram.org/*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 43]]), 'api.telegram.org/*/deleteMessage' => Http::response(['ok' => true, 'result' => true])]);

    $target = new InboxTarget(InboxKind::Comment, '-1001234567890:40:9', '-1001234567890:42');

    expect($source->inboxReply(($this->ctx)($channel), $target, 'Friday')->externalId)->toBe('-1001234567890:43')
        ->and($this->requestsTo('/sendMessage', 'POST')[0]->data())->toMatchArray(['chat_id' => '-1001234567890', 'text' => 'Friday', 'reply_parameters' => ['message_id' => 42, 'allow_sending_without_reply' => true]]);

    $source->inboxAct(($this->ctx)($channel), $target, InboxAction::Delete);

    expect($this->requestsTo('/deleteMessage', 'POST')[0]->data())->toMatchArray(['message_id' => 42]);

    // Telegram has no history: there is nothing to pull.
    expect($source->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since)->items)->toBe([])
        ->and($source->inboxManifest()->polling)->toBeFalse();
});
