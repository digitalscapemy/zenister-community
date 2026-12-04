<?php

use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ErrorKind;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Flows\RunStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookEventType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Support\BuildsFlows;

uses(BuildsFlows::class);

/*
| `flow_run.succeeded` and `flow_run.failed`: sent by the flow runner when
| a run ends, listed as sent in the event picker of the endpoint form.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-18 02:00:00', 'UTC'));
    Http::preventStrayRequests();
    $this->fakeDns();

    [$this->user, $this->team] = $this->workspace();
    $this->commentingPlatform();
    $this->fakeMedia();
    $this->channel = $this->fakeChannel($this->team, ['name' => 'Ada on X']);

    // Webhooks come with API access, on top of whatever the workspace has.
    $this->team->forceFill(['limit_overrides' => [...($this->team->limit_overrides ?? []), Feature::Api->value => ['value' => true]]])->save();
    app(Entitlements::class)->flush();
    app()->forgetScopedInstances();

    Queue::fake([DeliverWebhookJob::class]);

    $this->endpoint = fn (array $events) => WebhookEndpoint::factory()->events($events)->create(['team_id' => $this->team->id]);
    $this->deliveries = fn (WebhookEndpoint $endpoint) => WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->oldest()->get();
    $this->publish = function () {
        $post = $this->scheduled($this->user, $this->team, [$this->channel], '+1 hour', 'Hello world');
        $this->makeDue($post);
        $this->tick();
    };
});

it('delivers flow_run.succeeded to an endpoint that asked for it', function () {
    $succeeded = ($this->endpoint)(['flow_run.succeeded']);
    $failed = ($this->endpoint)(['flow_run.failed']);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'First!']],
    ]);

    ($this->publish)();

    $run = $this->onlyRun($flow);
    $delivery = ($this->deliveries)($succeeded)->sole();
    $body = json_decode($delivery->payload, true);

    expect($run->status)->toBe(RunStatus::Succeeded)
        ->and($delivery->event_type)->toBe('flow_run.succeeded')
        ->and($body)->toMatchArray(['type' => 'flow_run.succeeded', 'workspace_id' => $this->team->id, 'livemode' => true, 'test' => false])
        ->and($body['data']['flow_run'])->toMatchArray(['id' => $run->id, 'flow_id' => $flow->id, 'status' => 'succeeded'])
        ->and($body['data']['flow_run']['steps'][0])->toMatchArray(['index' => 0, 'type' => 'add_first_comment', 'error' => null])
        ->and(($this->deliveries)($failed))->toBeEmpty();

    Queue::assertPushed(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => true);
});

it('delivers flow_run.failed with the reason to an endpoint that asked for it', function () {
    $succeeded = ($this->endpoint)(['flow_run.succeeded']);
    $failed = ($this->endpoint)(['flow_run.failed']);

    $flow = $this->flow($this->user, $this->team, ['type' => 'post_published', 'config' => []], [
        ['type' => 'add_first_comment', 'config' => ['text' => 'First!']],
    ]);

    $this->platform->commentError = new ConnectorException(ErrorKind::Permanent, 'X refused the comment: duplicate content.');
    ($this->publish)();

    $run = $this->onlyRun($flow);
    $body = json_decode(($this->deliveries)($failed)->sole()->payload, true);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($body['type'])->toBe('flow_run.failed')
        ->and($body['data']['flow_run'])->toMatchArray(['id' => $run->id, 'status' => 'failed'])
        ->and($body['data']['flow_run']['steps'][0]['error'])->toBe(['code' => 'platform_error', 'message' => 'X refused the comment: duplicate content.'])
        ->and(($this->deliveries)($succeeded))->toBeEmpty();
});

it('lists the two flow events as sent in the event picker of the endpoint form', function () {
    expect(WebhookEventType::FlowRunSucceeded->isLive())->toBeTrue()
        ->and(WebhookEventType::FlowRunFailed->isLive())->toBeTrue();

    $this->actingAs($this->user)->withoutVite()
        ->get("/settings/workspaces/{$this->team->slug}/webhooks")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('events', function ($events) {
            $flows = collect($events)->where('group', 'Flows')->values();

            return $flows->pluck('name')->all() === ['flow_run.succeeded', 'flow_run.failed']
                && $flows->every(fn (array $event) => $event['live'] === true && $event['description'] !== '');
        }));
});
