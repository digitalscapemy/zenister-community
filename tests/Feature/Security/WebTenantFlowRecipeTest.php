<?php

use App\Actions\Engine\StartAfterPublish;
use App\Entitlements\Limit;
use App\Models\Flow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

/*
| `flows.recipe_key` names the template a flow was started from. Keys that
| start with `system.` are Zenister's own: the carrier of the composer's
| "after it is published" actions is found by its key, keeps running while
| soft-deleted, and its runs may be retried by whoever may publish. A member
| must not be able to give a flow of their own such a key.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->planFor($this->team, [Limit::ActiveFlows->value => 3, Limit::Channels->value => 5, Limit::PostsMonthly->value => 100]);
});

it('does not store a reserved recipe key sent by the flow builder', function () {
    $this->actingAs($this->user)
        ->post('/app/flows', [
            'name' => 'Looks like the carrier',
            'recipe_key' => StartAfterPublish::RECIPE,
            'trigger' => ['type' => 'post_published', 'config' => ['channel_ids' => []]],
            'conditions' => [],
            'actions' => [['type' => 'add_first_comment', 'delay_minutes' => 0, 'config' => ['text' => 'Hi']]],
        ])
        ->assertRedirect();

    $flow = Flow::query()->where('team_id', $this->team->id)->sole();

    expect($flow->recipe_key)->toBeNull()
        ->and(Flow::withTrashed()->where('recipe_key', StartAfterPublish::RECIPE)->count())->toBe(0);
});

it('keeps an ordinary recipe key', function () {
    $this->actingAs($this->user)
        ->post('/app/flows', [
            'name' => 'Link in the comments',
            'recipe_key' => 'first_comment_link',
            'trigger' => ['type' => 'post_published', 'config' => ['channel_ids' => []]],
            'conditions' => [],
            'actions' => [['type' => 'add_first_comment', 'delay_minutes' => 0, 'config' => ['text' => 'Hi']]],
        ])
        ->assertRedirect();

    expect(Flow::query()->where('team_id', $this->team->id)->sole()->recipe_key)->toBe('first_comment_link');
});
