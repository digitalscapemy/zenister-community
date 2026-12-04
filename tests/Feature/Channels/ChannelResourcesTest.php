<?php

use App\Enums\TeamRole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Posts\Support\BuildsPosts;
use Tests\Feature\Posts\Support\SocialChannels;

uses(BuildsPosts::class, SocialChannels::class);

/*
| The choices of a platform option, as the composer asks for them.
*/
beforeEach(function () {
    [$this->user, $this->team] = $this->workspace();
    Http::preventStrayRequests();
    $this->channel = $this->pinterestChannel($this->team);
    $this->base = "/app/channels/{$this->channel->id}/resources";

    $this->actingAs($this->user);
});

it('tells the composer which options a channel takes', function () {
    $options = collect($this->getJson('/app/posts/composer')->assertOk()->json('channels.0.options'))->keyBy('name');

    expect($options['board_id'])->toMatchArray(['label' => 'Board', 'type' => 'resource', 'required' => true, 'resource' => 'boards', 'depends_on' => null])
        ->and($options['board_section_id'])->toMatchArray(['type' => 'resource', 'required' => false, 'resource' => 'board_sections', 'depends_on' => 'board_id']);

    Http::assertNothingSent();
});

it('lists the boards of a Pinterest channel by id and name only', function () {
    Http::fake(['api.pinterest.com/v5/boards*' => Http::response(['items' => [
        ['id' => '901', 'name' => 'Recipes', 'privacy' => 'PUBLIC', 'description' => 'Dinner'],
        ['id' => '902', 'name' => 'Travel', 'privacy' => 'SECRET'],
        ['id' => '', 'name' => 'Broken'],
    ]])]);

    $this->getJson("{$this->base}/boards")
        ->assertOk()
        ->assertExactJson(['data' => [
            ['id' => '901', 'name' => 'Recipes'],
            ['id' => '902', 'name' => 'Travel'],
        ]]);
});

it('passes only the option a kind depends on, and asks nothing without it', function () {
    Http::fake(['api.pinterest.com/v5/boards/901/sections*' => Http::response(['items' => [
        ['id' => '77', 'name' => 'Soups'],
    ]])]);

    $this->getJson("{$this->base}/board_sections")->assertOk()->assertExactJson(['data' => []]);
    Http::assertNothingSent();

    $this->getJson("{$this->base}/board_sections?board_id=901&other=1")
        ->assertOk()
        ->assertExactJson(['data' => [['id' => '77', 'name' => 'Soups']]]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/boards/901/sections') && ! str_contains($request->url(), 'other'));
});

it('answers with the sentence of the platform when the listing fails', function () {
    Http::fake(['api.pinterest.com/*' => Http::response(['code' => 2, 'message' => 'Authentication failed.'], 401)]);

    $response = $this->getJson("{$this->base}/boards")->assertStatus(424);

    expect($response->json('message'))->toBeString()->not->toBe('')
        ->and($response->json('code'))->toBe('channel_reconnect_required');
});

it('refuses a board that is no board', function () {
    $this->getJson("{$this->base}/board_sections?board_id=../pins")
        ->assertStatus(422)
        ->assertJsonPath('code', 'platform_error');

    Http::assertNothingSent();
});

it('knows only the kinds the connector lists as options', function () {
    $this->getJson("{$this->base}/creator_info")->assertNotFound();
    $this->getJson("{$this->base}/Boards")->assertNotFound();

    Http::assertNothingSent();
});

it('is closed to other workspaces and to members who cannot write posts', function () {
    [$stranger] = $this->workspace();
    $viewer = $this->member($this->team, TeamRole::Viewer);

    $this->actingAs($viewer)->getJson("{$this->base}/boards")->assertForbidden();
    $this->actingAs($stranger)->getJson("{$this->base}/boards?workspace={$this->team->slug}")->assertForbidden();

    Http::assertNothingSent();
});
