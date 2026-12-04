<?php

use App\Enums\TeamRole;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Posts\Support\BuildsPosts;

uses(BuildsPosts::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));

    [$this->user, $this->team] = $this->workspace();
    $this->team->forceFill(['timezone' => 'Asia/Kuala_Lumpur'])->save();
    $this->fakePlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team);
    $this->base = '/app/posts';
});

it('sends guests to the login page', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->get("{$this->base}/new")->assertRedirect(route('login'));
    $this->get("{$this->base}/{$post->id}/edit")->assertRedirect(route('login'));
});

it('opens the composer for a new post with the workspace timezone', function () {
    $this->actingAs($this->user)
        ->get("{$this->base}/new")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('posts/composer')
            ->where('postId', null)
            ->where('timezone', 'Asia/Kuala_Lumpur')
            ->where('prefill', ['date' => null, 'channel' => null]));
});

it('carries the day and channel a new post was started from', function () {
    $this->actingAs($this->user)
        ->get("{$this->base}/new?date=2026-12-01&channel={$this->channel->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('prefill.date', '2026-12-01')
            ->where('prefill.channel', $this->channel->id));
});

it('ignores a day or channel that is not one', function () {
    $this->actingAs($this->user)
        ->get("{$this->base}/new?date=tomorrow&channel=1%20OR%201")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('prefill', ['date' => null, 'channel' => null]));
});

it('opens the composer for an existing post', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->actingAs($this->user)
        ->get("{$this->base}/{$post->id}/edit")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('posts/composer')
            ->where('postId', $post->id)
            ->where('timezone', 'Asia/Kuala_Lumpur')
            ->where('prefill', ['date' => null, 'channel' => null]));
});

it('falls back to UTC when the workspace timezone is not a real one', function () {
    $this->team->forceFill(['timezone' => 'Mars/Olympus_Mons'])->save();

    $this->actingAs($this->user->fresh())
        ->get("{$this->base}/new")
        ->assertInertia(fn (Assert $page) => $page->where('timezone', 'UTC'));
});

it('lets a contributor write a new post and a viewer only look', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $contributor = $this->member($this->team, TeamRole::Contributor);
    $this->actingAs($contributor)->get("{$this->base}/new")->assertOk();
    $this->actingAs($contributor)->get("{$this->base}/{$post->id}/edit")->assertOk();

    $viewer = $this->member($this->team, TeamRole::Viewer);
    $this->actingAs($viewer)->get("{$this->base}/new")->assertForbidden();
    $this->actingAs($viewer)->get("{$this->base}/{$post->id}/edit")->assertOk();
});

it('answers 404 for a post that does not exist or is not an ID', function () {
    $this->actingAs($this->user);

    $this->get("{$this->base}/00000000-0000-4000-8000-000000000000/edit")->assertNotFound();
    $this->get("{$this->base}/not-an-id/edit")->assertNotFound();
});

it('never opens a post of another workspace', function () {
    [$stranger, $other] = $this->workspace();
    $theirs = $this->draft($stranger, $other, [$this->fakeChannel($other)]);

    // Their post through my workspace: not found.
    $this->actingAs($this->user)->get("{$this->base}/{$theirs->id}/edit")->assertNotFound();

    // Their workspace's address: I am not a member.
    $this->actingAs($this->user)->get("/app/posts/{$theirs->id}/edit?workspace={$other->slug}")->assertForbidden();
    $this->actingAs($this->user)->get("/app/posts/new?workspace={$other->slug}")->assertForbidden();
});

it('keeps the JSON routes next to the pages working', function () {
    $post = $this->draft($this->user, $this->team, [$this->channel]);

    $this->actingAs($this->user);

    $this->getJson("{$this->base}/composer")->assertOk()->assertJsonPath('timezone', 'Asia/Kuala_Lumpur');
    $this->getJson("{$this->base}/calendar?from=2026-11-01&to=2026-11-30")->assertOk();
    $this->getJson("{$this->base}/{$post->id}")->assertOk()->assertJsonPath('post.id', $post->id);
});

it('tells Plan the workspace timezone', function () {
    $this->actingAs($this->user)
        ->get('/app/plan')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('plan')
            ->where('timezone', 'Asia/Kuala_Lumpur')
            ->where('connectedChannels', 1));
});
