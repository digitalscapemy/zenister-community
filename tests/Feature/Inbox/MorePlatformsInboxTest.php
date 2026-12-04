<?php

use App\Actions\Inbox\IngestInboxItems;
use App\Actions\Inbox\QueueInboxSyncs;
use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\InboxSource;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Inbox\InboxAction;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxTarget;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\TokenSet;
use App\Inbox\InboxSources;
use App\Jobs\Inbox\SyncInboxJob;
use App\Models\Channel;
use App\Models\InboxThread;
use App\Support\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Channels\ConnectsChannels;
use Tests\Feature\Inbox\Support\UsesInbox;
use Tests\Feature\Posts\Support\RealChannels;

uses(ConnectsChannels::class, RealChannels::class, UsesInbox::class);

/*
| The inboxes of Threads, X, LinkedIn Pages and WordPress, against
| `Http::fake`: what is asked of the platform and what comes back as
| InboxItems. None of this has met a real account; the docblock of each
| `…Inbox` trait lists what has to be checked there.
*/

beforeEach(function () {
    $this->freezeSecond();
    [$this->user, $this->team] = $this->workspace();
    $this->withInbox($this->team);
    Http::preventStrayRequests();

    $this->source = fn (Channel $channel): InboxSource => app(InboxSources::class)->source($channel->platform);
    $this->ctx = fn (Channel $channel) => app(ChannelContexts::class)->for($channel);
    $this->since = CarbonImmutable::now()->subDays(7);
    $this->token = fn () => new TokenSet('the-token', 'the-refresh', CarbonImmutable::now()->addDays(30), refreshable: true);

    $this->threads = function (array $attributes = []): Channel {
        $this->enableConnector('threads', ['app_id' => 'th-id', 'app_secret' => 'th-secret-0123456789']);

        return $this->channelWithTokens($this->team, 'threads', ($this->token)(), [
            'external_id' => '9001', 'kind' => 'profile', 'name' => 'Corner Bakery', 'handle' => '@cornerbakery',
            'scopes' => ['threads_basic', 'threads_content_publish', 'threads_read_replies', 'threads_manage_replies', 'threads_manage_mentions'],
            ...$attributes,
        ]);
    };

    $this->x = function (array $attributes = []): Channel {
        $this->enableConnector('x', ['client_id' => 'x-id', 'client_secret' => 'x-secret-0123456789']);

        return $this->channelWithTokens($this->team, 'x', ($this->token)(), [
            'external_id' => '100', 'kind' => 'profile', 'name' => 'Corner Bakery', 'handle' => '@cornerbakery',
            'scopes' => ['tweet.read', 'tweet.write', 'users.read', 'offline.access', 'like.write', 'tweet.moderate.write', 'dm.read', 'dm.write'],
            ...$attributes,
        ]);
    };

    $this->linkedin = function (array $attributes = []): Channel {
        $this->enableConnector('linkedin', ['client_id' => 'li-id', 'client_secret' => 'li-secret-0123456789']);

        return $this->channelWithTokens($this->team, 'linkedin', ($this->token)(), [
            'external_id' => 'urn:li:organization:55', 'kind' => 'page', 'name' => 'Corner Bakery',
            'scopes' => ['w_member_social', 'w_organization_social', 'rw_organization_admin', 'r_organization_social'],
            'metadata' => ['account_type' => 'organization'],
            ...$attributes,
        ]);
    };
});

afterEach(fn () => SafeHttp::resolveUsing(null));

/*
| Which platforms
*/
it('claims an inbox in the catalog only for platforms whose connector has one', function () {
    $catalog = app(ConnectorCatalog::class);
    $sources = app(InboxSources::class);

    foreach ($catalog->all() as $platform => $definition) {
        $has = $sources->manifest($platform) !== null;

        expect($definition->supports('inbox'))->toBe($has, $platform)
            // Inbox scopes are only asked for where there is an inbox to use them.
            ->and(isset($definition->scopes['inbox']) && ! $has)->toBeFalse($platform);
    }

    expect($catalog->get('tiktok')->supports('inbox'))->toBeFalse()
        ->and($catalog->get('pinterest')->supports('inbox'))->toBeFalse()
        ->and($catalog->get('tumblr')->supports('inbox'))->toBeFalse()
        ->and($catalog->get('wordpress')->supports('inbox'))->toBeTrue()
        ->and($catalog->get('x')->scopes['inbox'])->toBe(['like.write', 'tweet.moderate.write', 'dm.read', 'dm.write'])
        ->and($catalog->get('threads')->scopes['inbox'])->toContain('threads_manage_mentions');
});

/*
| Threads
*/
it('reads the replies under a Threads account\'s posts, at every level', function () {
    $channel = ($this->threads)();

    Http::fake([
        'graph.threads.net/v1.0/9001/threads*' => Http::response(['data' => [
            ['id' => 'p1', 'text' => 'Fresh sourdough today', 'permalink' => 'https://www.threads.net/@cornerbakery/post/p1', 'timestamp' => now()->subDay()->toIso8601String()],
        ]]),
        'graph.threads.net/v1.0/p1/conversation*' => Http::response(['data' => [
            ['id' => 'r3', 'text' => 'Thanks!', 'username' => 'sitinur', 'timestamp' => now()->subMinutes(5)->toIso8601String(), 'replied_to' => ['id' => 'r2'], 'root_post' => ['id' => 'p1'], 'hide_status' => 'NOT_HUSHED'],
            ['id' => 'r2', 'text' => 'We open at 7.', 'username' => 'cornerbakery', 'timestamp' => now()->subMinutes(20)->toIso8601String(), 'replied_to' => ['id' => 'r1'], 'is_reply_owned_by_me' => true],
            ['id' => 'r1', 'text' => 'What time do you open?', 'username' => 'sitinur', 'timestamp' => now()->subHour()->toIso8601String(), 'replied_to' => ['id' => 'p1'], 'permalink' => 'https://www.threads.net/@sitinur/post/r1', 'media_type' => 'IMAGE', 'media_url' => 'https://cdn.example/r1.jpg', 'hide_status' => 'HIDDEN'],
            ['id' => 'r0', 'text' => 'Too old', 'username' => 'old', 'timestamp' => now()->subDays(30)->toIso8601String(), 'replied_to' => ['id' => 'p1']],
        ]]),
    ]);

    $items = collect(($this->source)($channel)->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since)->items)->keyBy('externalId');

    expect($items->keys()->all())->toBe(['r3', 'r2', 'r1'])
        ->and($items['r1']->threadExternalId)->toBe('r1')
        ->and($items['r1']->parentExternalId)->toBeNull()
        ->and($items['r1']->author->handle)->toBe('@sitinur')
        ->and($items['r1']->postExternalId)->toBe('p1')
        ->and($items['r1']->postExcerpt)->toBe('Fresh sourdough today')
        ->and($items['r1']->hidden)->toBeTrue()
        ->and($items['r1']->attachments)->toBe([['type' => 'image', 'url' => 'https://cdn.example/r1.jpg']])
        // The account's own answer and the answer to it hang under the first reply.
        ->and($items['r2']->fromSelf)->toBeTrue()
        ->and($items['r2']->threadExternalId)->toBe('r1')
        ->and($items['r3']->threadExternalId)->toBe('r1')
        ->and($items['r3']->parentExternalId)->toBe('r2')
        ->and($items['r3']->hidden)->toBeFalse()
        ->and($this->requestsTo('/9001/threads')[0]->hasHeader('Authorization', 'Bearer the-token'))->toBeTrue();

    // Stored, it is one conversation that the account has answered and the person wrote in again.
    app(IngestInboxItems::class)->handle($channel, $items->values()->all());

    $thread = InboxThread::query()->sole();

    expect($thread->message_count)->toBe(3)
        ->and($thread->unread_count)->toBe(1)
        ->and($thread->participant['handle'])->toBe('@sitinur');
});

it('reads every page of a Threads post\'s conversation', function () {
    $channel = ($this->threads)();
    $reply = fn (string $id, string $to) => ['id' => $id, 'text' => $id, 'username' => 'sitinur', 'timestamp' => now()->subMinutes(5)->toIso8601String(), 'replied_to' => ['id' => $to]];

    Http::fake([
        'graph.threads.net/v1.0/9001/threads*' => Http::response(['data' => [['id' => 'p1', 'timestamp' => now()->subDay()->toIso8601String()]]]),
        'graph.threads.net/v1.0/p1/conversation*' => Http::sequence()
            ->push(['data' => [$reply('r2', 'r1')], 'paging' => ['cursors' => ['after' => 'A1'], 'next' => 'https://graph.threads.net/next']])
            ->push(['data' => [$reply('r1', 'p1')], 'paging' => ['cursors' => ['after' => 'A2']]]),
    ]);

    $items = collect(($this->source)($channel)->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since)->items)->keyBy('externalId');

    $pages = $this->requestsTo('/p1/conversation');

    expect($items->keys()->sort()->values()->all())->toBe(['r1', 'r2'])
        ->and($items['r2']->parentExternalId)->toBe('r1')
        ->and($pages)->toHaveCount(2)
        ->and($pages[1]->data())->toMatchArray(['after' => 'A1']);
});

it('reads Threads mentions, answers with a published reply, and hides a reply', function () {
    $channel = ($this->threads)();
    $source = ($this->source)($channel);

    Http::fake([
        'graph.threads.net/v1.0/9001/mentions*' => Http::response(['data' => [
            ['id' => 'm1', 'text' => 'Best bread: @cornerbakery', 'username' => 'ravi', 'timestamp' => now()->subHour()->toIso8601String(), 'permalink' => 'https://www.threads.net/@ravi/post/m1'],
        ]]),
        'graph.threads.net/v1.0/9001/threads' => Http::response(['id' => 'container-1']),
        'graph.threads.net/v1.0/9001/threads_publish' => Http::response(['id' => 'reply-1']),
        'graph.threads.net/v1.0/container-1*' => Http::response(['status' => 'FINISHED']),
        'graph.threads.net/v1.0/reply-1*' => Http::response(['permalink' => 'https://www.threads.net/@cornerbakery/post/reply-1']),
        'graph.threads.net/v1.0/r1/manage_reply' => Http::response(['success' => true]),
    ]);

    $items = $source->inboxPull(($this->ctx)($channel), InboxKind::Mention, $this->since)->items;

    expect($items)->toHaveCount(1)
        ->and($items[0]->kind)->toBe(InboxKind::Mention)
        ->and($items[0]->threadExternalId)->toBe('m1')
        ->and($items[0]->author->profileUrl)->toBe('https://www.threads.net/@ravi');

    $sent = $source->inboxReply(($this->ctx)($channel), new InboxTarget(InboxKind::Mention, 'm1', 'm1'), 'Thank you!');

    expect($sent->externalId)->toBe('reply-1')
        ->and($sent->url)->toBe('https://www.threads.net/@cornerbakery/post/reply-1')
        ->and($this->requestsTo('/9001/threads', 'POST')[0]->data())->toMatchArray(['media_type' => 'TEXT', 'text' => 'Thank you!', 'reply_to_id' => 'm1'])
        ->and($this->requestsTo('/threads_publish', 'POST')[0]->data())->toMatchArray(['creation_id' => 'container-1']);

    $source->inboxAct(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, 'r1', 'r1'), InboxAction::Hide);

    expect($this->requestsTo('/r1/manage_reply', 'POST')[0]->data())->toMatchArray(['hide' => 'true']);

    expect(fn () => $source->inboxAct(($this->ctx)($channel), new InboxTarget(InboxKind::Comment, 'r1', 'r1'), InboxAction::Like))->toThrow(NotImplementedYet::class);
});

it('asks a Threads channel without the reply permissions to reconnect', function () {
    $old = ($this->threads)(['scopes' => ['threads_basic', 'threads_content_publish']]);
    $sources = app(InboxSources::class);

    expect($sources->kindsFor($old))->toBe([])
        ->and($sources->needsReconnect($old))->toBeTrue()
        ->and($sources->missingScopes($old, InboxKind::Mention))->toBe(['threads_manage_mentions']);
});

/*
| X
*/
it('splits the X mentions timeline into replies to the account and mentions of it', function () {
    $channel = ($this->x)();

    Http::fake(['api.x.com/2/users/100/mentions*' => Http::response([
        'data' => [
            ['id' => '1803', 'text' => '@cornerbakery what time do you open?', 'author_id' => '7', 'created_at' => now()->subMinutes(10)->toIso8601String(), 'conversation_id' => '1700', 'in_reply_to_user_id' => '100', 'referenced_tweets' => [['type' => 'replied_to', 'id' => '1700']], 'attachments' => ['media_keys' => ['3_1']]],
            ['id' => '1802', 'text' => 'Lunch at @cornerbakery', 'author_id' => '8', 'created_at' => now()->subMinutes(30)->toIso8601String(), 'conversation_id' => '1802'],
            ['id' => '1801', 'text' => '@cornerbakery thanks all', 'author_id' => '100', 'created_at' => now()->subHour()->toIso8601String(), 'conversation_id' => '1700', 'in_reply_to_user_id' => '100'],
        ],
        'includes' => [
            'users' => [['id' => '7', 'name' => 'Siti Nur', 'username' => 'sitinur', 'profile_image_url' => 'https://cdn.example/siti.jpg'], ['id' => '8', 'name' => 'Ravi', 'username' => 'ravi']],
            'media' => [['media_key' => '3_1', 'type' => 'photo', 'url' => 'https://cdn.example/photo.jpg']],
        ],
    ])]);

    $comments = ($this->source)($channel)->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since);
    $mentions = ($this->source)($channel)->inboxPull(($this->ctx)($channel), InboxKind::Mention, $this->since, ['since_id' => '1500']);

    expect($comments->items)->toHaveCount(1)
        ->and($comments->items[0]->externalId)->toBe('1803')
        ->and($comments->items[0]->parentExternalId)->toBe('1700')
        ->and($comments->items[0]->postExternalId)->toBe('1700')
        ->and($comments->items[0]->author->name)->toBe('Siti Nur')
        ->and($comments->items[0]->author->handle)->toBe('@sitinur')
        ->and($comments->items[0]->url)->toBe('https://x.com/sitinur/status/1803')
        ->and($comments->items[0]->attachments)->toBe([['type' => 'image', 'url' => 'https://cdn.example/photo.jpg']])
        ->and($comments->cursor)->toBe(['since_id' => '1803'])
        ->and($mentions->items)->toHaveCount(1)
        ->and($mentions->items[0]->externalId)->toBe('1802')
        ->and($mentions->items[0]->parentExternalId)->toBeNull();

    [$first, $second] = $this->requestsTo('/users/100/mentions');

    // The first pull goes by time, the ones after it by the newest ID seen.
    expect($first->data())->toHaveKey('start_time')->not->toHaveKey('since_id')
        ->and($second->data())->toHaveKey('since_id', '1500')->not->toHaveKey('start_time')
        ->and($first->hasHeader('Authorization', 'Bearer the-token'))->toBeTrue();
});

it('answers, likes and hides on X', function () {
    $channel = ($this->x)();
    $source = ($this->source)($channel);
    $reply = new InboxTarget(InboxKind::Comment, '1803', '1803');

    Http::fake([
        'api.x.com/2/tweets' => Http::response(['data' => ['id' => '1900', 'text' => 'We open at 7.']], 201),
        'api.x.com/2/users/100/likes' => Http::response(['data' => ['liked' => true]]),
        'api.x.com/2/users/100/likes/1803' => Http::response(['data' => ['liked' => false]]),
        'api.x.com/2/tweets/1803/hidden' => Http::response(['data' => ['hidden' => true]]),
    ]);

    $sent = $source->inboxReply(($this->ctx)($channel), $reply, 'We open at 7.');

    expect($sent->externalId)->toBe('1900')
        ->and($sent->url)->toBe('https://x.com/cornerbakery/status/1900')
        ->and($this->requestsTo('/2/tweets', 'POST')[0]->data())->toBe(['text' => 'We open at 7.', 'reply' => ['in_reply_to_tweet_id' => '1803']]);

    $source->inboxAct(($this->ctx)($channel), $reply, InboxAction::Like);
    $source->inboxAct(($this->ctx)($channel), $reply, InboxAction::Unlike);
    $source->inboxAct(($this->ctx)($channel), $reply, InboxAction::Hide);

    expect($this->requestsTo('/users/100/likes', 'POST')[0]->data())->toBe(['tweet_id' => '1803'])
        ->and($this->requestsTo('/users/100/likes/1803', 'DELETE'))->toHaveCount(1)
        ->and($this->requestsTo('/tweets/1803/hidden', 'PUT')[0]->data())->toBe(['hidden' => true]);

    expect(fn () => $source->inboxAct(($this->ctx)($channel), $reply, InboxAction::Delete))->toThrow(NotImplementedYet::class);
});

it('reads X direct messages as conversations with the other person, and answers in them', function () {
    $channel = ($this->x)();
    $source = ($this->source)($channel);

    Http::fake([
        'api.x.com/2/dm_events*' => Http::response([
            'data' => [
                ['id' => 'e2', 'text' => 'Yes, until 6.', 'sender_id' => '100', 'dm_conversation_id' => '7-100', 'created_at' => now()->subMinutes(5)->toIso8601String()],
                ['id' => 'e1', 'text' => 'Are you open today?', 'sender_id' => '7', 'dm_conversation_id' => '7-100', 'created_at' => now()->subMinutes(9)->toIso8601String(), 'participant_ids' => ['7', '100']],
                ['id' => 'e0', 'text' => 'Long ago', 'sender_id' => '7', 'dm_conversation_id' => '7-100', 'created_at' => now()->subDays(20)->toIso8601String()],
            ],
            'includes' => ['users' => [['id' => '7', 'name' => 'Siti Nur', 'username' => 'sitinur']]],
        ]),
        'api.x.com/2/dm_conversations/7-100/messages' => Http::response(['data' => ['dm_conversation_id' => '7-100', 'dm_event_id' => 'e3']], 201),
    ]);

    $items = $source->inboxPull(($this->ctx)($channel), InboxKind::DirectMessage, $this->since)->items;

    expect($items)->toHaveCount(2)
        ->and($items[0]->fromSelf)->toBeTrue()
        ->and($items[0]->threadExternalId)->toBe('7-100')
        ->and($items[0]->participant->name)->toBe('Siti Nur')
        ->and($items[1]->author->handle)->toBe('@sitinur');

    app(IngestInboxItems::class)->handle($channel, $items);

    $thread = InboxThread::query()->sole();

    expect($thread->kind)->toBe(InboxKind::DirectMessage)
        ->and($thread->participant['name'])->toBe('Siti Nur')
        ->and($thread->unread_count)->toBe(0);

    $sent = $source->inboxReply(($this->ctx)($channel), new InboxTarget(InboxKind::DirectMessage, '7-100', 'e1', participantId: '7'), 'See you soon');

    expect($sent->externalId)->toBe('e3')
        ->and($this->requestsTo('/dm_conversations/7-100/messages', 'POST')[0]->data())->toBe(['text' => 'See you soon']);
});

it('reads X replies without the message permissions, and says when the API plan does not allow reading', function () {
    $channel = ($this->x)(['scopes' => ['tweet.read', 'tweet.write', 'users.read', 'offline.access']]);
    $sources = app(InboxSources::class);

    expect(array_map(fn ($kind) => $kind->value, $sources->kindsFor($channel)))->toBe(['comment', 'mention'])
        ->and($sources->missingScopes($channel, InboxKind::DirectMessage))->toBe(['dm.read', 'dm.write']);

    Http::fake(['api.x.com/2/users/100/mentions*' => Http::response(['title' => 'Client Forbidden', 'reason' => 'client-not-enrolled', 'detail' => 'Not enrolled'], 403)]);

    expect(fn () => ($this->source)($channel)->inboxPull(($this->ctx)($channel), InboxKind::Mention, $this->since))->toThrow(ConnectorException::class);
});

/*
| LinkedIn
*/
it('reads the comments on a LinkedIn Page\'s posts with the answers under them', function () {
    $channel = ($this->linkedin)();
    $comment = 'urn:li:comment:(urn:li:activity:1,10)';

    Http::fake([
        'api.linkedin.com/rest/posts*' => Http::response(['elements' => [['id' => 'urn:li:share:1', 'commentary' => 'We are hiring bakers']]]),
        'api.linkedin.com/rest/socialActions/urn%3Ali%3Ashare%3A1/comments*' => Http::response(['elements' => [
            ['id' => '10', 'commentUrn' => $comment, 'actor' => 'urn:li:person:abc', 'object' => 'urn:li:activity:1', 'message' => ['text' => 'Is this full time?'], 'created' => ['time' => now()->subHour()->getTimestampMs()], 'commentsSummary' => ['aggregatedTotalComments' => 1]],
            ['id' => '9', 'commentUrn' => 'urn:li:comment:(urn:li:activity:1,9)', 'actor' => 'urn:li:person:old', 'object' => 'urn:li:activity:1', 'message' => ['text' => 'Too old'], 'created' => ['time' => now()->subDays(40)->getTimestampMs()]],
        ]]),
        'api.linkedin.com/rest/socialActions/urn%3Ali%3Acomment%3A%28urn%3Ali%3Aactivity%3A1%2C10%29/comments*' => Http::response(['elements' => [
            ['id' => '11', 'commentUrn' => 'urn:li:comment:(urn:li:activity:1,11)', 'actor' => 'urn:li:organization:55', 'object' => 'urn:li:activity:1', 'parentComment' => $comment, 'message' => ['text' => 'Yes, full time.'], 'created' => ['time' => now()->subMinutes(30)->getTimestampMs()]],
        ]]),
        'api.linkedin.com/rest/people*' => Http::response(['results' => ['(id:abc)' => ['id' => 'abc', 'localizedFirstName' => 'Siti', 'localizedLastName' => 'Nur', 'vanityName' => 'sitinur']]]),
    ]);

    $items = collect(($this->source)($channel)->inboxPull(($this->ctx)($channel), InboxKind::Comment, $this->since)->items)->keyBy('externalId');

    expect($items)->toHaveCount(2)
        ->and($items[$comment]->threadExternalId)->toBe($comment)
        ->and($items[$comment]->author->name)->toBe('Siti Nur')
        ->and($items[$comment]->author->profileUrl)->toBe('https://www.linkedin.com/in/sitinur/')
        ->and($items[$comment]->postExternalId)->toBe('urn:li:share:1')
        ->and($items[$comment]->postExcerpt)->toBe('We are hiring bakers')
        ->and($items[$comment]->threadMeta)->toBe(['post_urn' => 'urn:li:share:1', 'object' => 'urn:li:activity:1'])
        ->and($items['urn:li:comment:(urn:li:activity:1,11)']->fromSelf)->toBeTrue()
        ->and($items['urn:li:comment:(urn:li:activity:1,11)']->threadExternalId)->toBe($comment);

    $posts = $this->requestsTo('/rest/posts')[0];

    expect($posts->hasHeader('X-RestLi-Method', 'FINDER'))->toBeTrue()
        ->and($posts->hasHeader('LinkedIn-Version'))->toBeTrue()
        ->and($posts->data())->toMatchArray(['q' => 'author', 'author' => 'urn:li:organization:55'])
        ->and($this->requestsTo('/rest/people')[0]->url())->toContain('ids=List((id:abc))');
});

it('answers a LinkedIn comment as the Page and likes it', function () {
    $channel = ($this->linkedin)();
    $source = ($this->source)($channel);
    $comment = 'urn:li:comment:(urn:li:activity:1,10)';
    $target = new InboxTarget(InboxKind::Comment, $comment, $comment, postExternalId: 'urn:li:share:1', threadMeta: ['post_urn' => 'urn:li:share:1', 'object' => 'urn:li:activity:1']);

    Http::fake([
        'api.linkedin.com/rest/socialActions/*/comments' => Http::response(['id' => '12', 'object' => 'urn:li:activity:1'], 201),
        'api.linkedin.com/rest/reactions*' => Http::response([], 201),
    ]);

    $sent = $source->inboxReply(($this->ctx)($channel), $target, 'Yes, full time.');

    expect($sent->externalId)->toBe('urn:li:comment:(urn:li:activity:1,12)')
        ->and($this->requestsTo('/comments', 'POST')[0]->data())->toBe([
            'actor' => 'urn:li:organization:55',
            'object' => 'urn:li:activity:1',
            'parentComment' => $comment,
            'message' => ['text' => 'Yes, full time.'],
        ]);

    $source->inboxAct(($this->ctx)($channel), $target, InboxAction::Like);
    $source->inboxAct(($this->ctx)($channel), $target, InboxAction::Unlike);

    expect($this->requestsTo('/rest/reactions', 'POST')[0]->data())->toBe(['root' => $comment, 'reactionType' => 'LIKE'])
        ->and($this->requestsTo('/rest/reactions?actor=urn%3Ali%3Aorganization%3A55', 'POST'))->toHaveCount(1)
        ->and($this->requestsTo('/rest/reactions/(actor:', 'DELETE'))->toHaveCount(1);

    expect(fn () => $source->inboxAct(($this->ctx)($channel), $target, InboxAction::Hide))->toThrow(NotImplementedYet::class);
});

it('gives a LinkedIn profile no inbox, and does not ask it to reconnect for one', function () {
    Queue::fake();
    $profile = ($this->linkedin)(['external_id' => 'urn:li:person:me', 'kind' => 'profile', 'scopes' => ['openid', 'profile', 'w_member_social'], 'metadata' => []]);
    $page = ($this->linkedin)();
    $sources = app(InboxSources::class);

    expect($sources->appliesTo($profile))->toBeFalse()
        ->and($sources->kindsFor($profile))->toBe([])
        ->and($sources->needsReconnect($profile))->toBeFalse()
        ->and($sources->appliesTo($page))->toBeTrue()
        ->and($sources->kindsFor($page))->toBe([InboxKind::Comment])
        ->and(($this->source)($profile)->inboxPull(($this->ctx)($profile), InboxKind::Comment, $this->since)->items)->toBe([]);

    expect(app(QueueInboxSyncs::class)->handle($this->team))->toBe(1);

    Queue::assertPushed(fn (SyncInboxJob $job) => $job->channelId === $page->id);
});

/*
| WordPress
*/
it('reads the comments of a WordPress site, replies joining the comment they answer', function () {
    $blog = $this->wordpressChannel($this->team);

    Http::fake(['blog.example.org/wp-json/wp/v2/comments*' => Http::response([
        ['id' => 43, 'post' => 7, 'parent' => 42, 'author' => 3, 'author_name' => 'Ada', 'date_gmt' => now()->subMinutes(10)->format('Y-m-d\TH:i:s'), 'content' => ['rendered' => '<p>We open at 7.</p>'], 'link' => 'https://blog.example.org/bread/#comment-43', 'status' => 'approved', 'type' => 'comment'],
        ['id' => 42, 'post' => 7, 'parent' => 0, 'author' => 0, 'author_name' => 'Siti &amp; Nur', 'author_url' => 'https://siti.example', 'date_gmt' => now()->subHour()->format('Y-m-d\TH:i:s'), 'content' => ['rendered' => '<p>What time do you open?<br />Asking for a friend.</p>'], 'link' => 'https://blog.example.org/bread/#comment-42', 'status' => 'hold', 'type' => 'comment', 'author_avatar_urls' => ['24' => 'https://cdn.example/24.png', '96' => 'https://cdn.example/96.png'], '_embedded' => ['up' => [['title' => ['rendered' => 'Our bread'], 'link' => 'https://blog.example.org/bread/']]]],
        ['id' => 41, 'post' => 7, 'parent' => 0, 'author_name' => 'Bot', 'date_gmt' => now()->subHour()->format('Y-m-d\TH:i:s'), 'content' => ['rendered' => 'ping'], 'type' => 'pingback'],
    ])]);

    $items = collect(($this->source)($blog)->inboxPull(($this->ctx)($blog), InboxKind::Comment, $this->since)->items)->keyBy('externalId');

    expect($items->keys()->all())->toBe([43, 42])
        ->and($items['42']->threadExternalId)->toBe('42')
        ->and($items['42']->body)->toBe("What time do you open?\nAsking for a friend.")
        ->and($items['42']->author->name)->toBe('Siti & Nur')
        ->and($items['42']->author->avatarUrl)->toBe('https://cdn.example/96.png')
        ->and($items['42']->hidden)->toBeTrue()
        ->and($items['42']->postExternalId)->toBe('7')
        ->and($items['42']->postExcerpt)->toBe('Our bread')
        ->and($items['42']->postUrl)->toBe('https://blog.example.org/bread/')
        // The connected user's own answer.
        ->and($items['43']->fromSelf)->toBeTrue()
        ->and($items['43']->threadExternalId)->toBeNull()
        ->and($items['43']->parentExternalId)->toBe('42');

    $request = $this->requestsTo('/wp/v2/comments')[0];

    expect($request->hasHeader('Authorization', 'Basic '.base64_encode('ada:abcd efgh ijkl mnop qrst uvwx')))->toBeTrue()
        ->and($request->url())->toContain('status=all')->toContain('context=edit')->toContain('_embed=up');

    app(IngestInboxItems::class)->handle($blog, $items->values()->all());

    $thread = InboxThread::query()->sole();

    expect($thread->message_count)->toBe(2)
        ->and($thread->external_thread_id)->toBe('42')
        ->and($thread->unread_count)->toBe(0);
});

it('reads only approved WordPress comments when the user may not moderate', function () {
    $blog = $this->wordpressChannel($this->team);

    Http::fakeSequence('blog.example.org/wp-json/wp/v2/comments*')
        ->push(['code' => 'rest_forbidden_param', 'message' => 'Query parameter not permitted: status'], 403)
        ->push([['id' => 5, 'post' => 7, 'parent' => 0, 'author_name' => 'Ravi', 'date_gmt' => now()->subHour()->format('Y-m-d\TH:i:s'), 'content' => ['rendered' => 'Nice'], 'status' => 'approved']]);

    $items = ($this->source)($blog)->inboxPull(($this->ctx)($blog), InboxKind::Comment, $this->since)->items;

    expect($items)->toHaveCount(1)
        ->and($this->requestsTo('/wp/v2/comments')[1]->url())->not->toContain('status=all');
});

it('answers, holds, approves and deletes a WordPress comment', function () {
    $blog = $this->wordpressChannel($this->team);
    $source = ($this->source)($blog);
    $comment = new InboxTarget(InboxKind::Comment, '42', '42', postExternalId: '7');

    Http::fake([
        'blog.example.org/wp-json/wp/v2/comments' => Http::response(['id' => 44, 'link' => 'https://blog.example.org/bread/#comment-44', 'status' => 'approved'], 201),
        'blog.example.org/wp-json/wp/v2/comments/42' => Http::response(['id' => 42]),
    ]);

    $sent = $source->inboxReply(($this->ctx)($blog), $comment, 'We open at 7.');

    expect($sent->externalId)->toBe('44')
        ->and($sent->url)->toBe('https://blog.example.org/bread/#comment-44')
        ->and($this->requestsTo('/wp/v2/comments', 'POST')[0]->data())->toBe(['post' => 7, 'parent' => 42, 'content' => 'We open at 7.']);

    $source->inboxAct(($this->ctx)($blog), $comment, InboxAction::Hide);
    $source->inboxAct(($this->ctx)($blog), $comment, InboxAction::Unhide);
    $source->inboxAct(($this->ctx)($blog), $comment, InboxAction::Delete);

    $writes = $this->requestsTo('/wp/v2/comments/42');

    expect($writes[0]->data())->toBe(['status' => 'hold'])
        ->and($writes[1]->data())->toBe(['status' => 'approved'])
        ->and($writes[2]->method())->toBe('DELETE');

    expect(fn () => $source->inboxAct(($this->ctx)($blog), $comment, InboxAction::Like))->toThrow(NotImplementedYet::class);
});

it('says in plain words when WordPress does not let the user moderate', function () {
    $blog = $this->wordpressChannel($this->team);

    Http::fake(['blog.example.org/wp-json/wp/v2/comments/42' => Http::response(['code' => 'rest_cannot_edit', 'message' => 'Sorry, you are not allowed to edit this comment.'], 403)]);

    expect(fn () => ($this->source)($blog)->inboxAct(($this->ctx)($blog), new InboxTarget(InboxKind::Comment, '42', '42'), InboxAction::Hide))
        ->toThrow(ConnectorException::class, 'An Editor or Administrator can.');
});
