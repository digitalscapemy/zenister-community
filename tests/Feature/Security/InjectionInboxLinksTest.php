<?php

use App\Inbox\InboxPresenter;
use App\Models\InboxThread;

/*
| Addresses in the inbox come from platforms and from servers members name
| (a Mastodon instance, a WordPress site). Only web addresses may reach a
| link on the screen or an API client.
*/

it('keeps only web addresses among the links of a conversation', function () {
    $thread = InboxThread::factory()->create([
        'external_url' => 'javascript:alert(document.cookie)',
        'external_post_url' => 'data:text/html,<script>alert(1)</script>',
        'participant' => [
            'id' => 'person-1',
            'name' => 'Mallory',
            'handle' => 'mallory',
            'avatar_url' => 'javascript:alert(1)',
            'profile_url' => ' javascript:alert(1)',
        ],
    ]);

    $row = app(InboxPresenter::class)->thread($thread->refresh());

    expect($row['external_url'])->toBeNull()
        ->and($row['participant']['profile_url'])->toBeNull()
        ->and($row['participant']['avatar_url'])->toBeNull()
        ->and($row['participant']['name'])->toBe('Mallory');
});

it('passes a web address through unchanged', function () {
    expect(InboxPresenter::link('https://mastodon.example/@ada/1?x=1&y=2#top'))->toBe('https://mastodon.example/@ada/1?x=1&y=2#top')
        ->and(InboxPresenter::link('http://blog.example.org/?p=5'))->toBe('http://blog.example.org/?p=5')
        ->and(InboxPresenter::link('JAVASCRIPT:alert(1)'))->toBeNull()
        ->and(InboxPresenter::link('https://a.example/"><script>'))->toBeNull()
        ->and(InboxPresenter::link('vbscript:x'))->toBeNull()
        ->and(InboxPresenter::link('//evil.example'))->toBeNull()
        ->and(InboxPresenter::link(null))->toBeNull();
});
