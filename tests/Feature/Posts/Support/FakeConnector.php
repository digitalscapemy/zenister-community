<?php

namespace Tests\Feature\Posts\Support;

use App\Connectors\ConnectorCatalog;
use App\Connectors\Contracts\AuthFlow;
use App\Connectors\Contracts\Connector;
use App\Connectors\Contracts\Publisher;
use App\Connectors\Exceptions\NotImplementedYet;
use App\Connectors\Manifest\Manifest;
use App\Connectors\Manifest\PostType;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelProfile;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectAttempt;
use App\Connectors\Runtime\ConnectChallenge;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;
use App\Connectors\Runtime\TokenSet;
use Closure;
use Throwable;

/**
 * A scripted platform for the engine tests, registered in place of a real
 * connector. It records every "platform call" (`$calls`), so a test can
 * prove a post went out exactly once, and answers each step with whatever
 * the test queued for it: a result, an exception, or a closure.
 *
 * By default a request is one non-repeatable `publish` step, plus one
 * non-repeatable `thread:N` step per thread part, plus a repeatable
 * `media:N:upload` step per file.
 */
class FakeConnector implements AuthFlow, Connector, Publisher
{
    /** @var list<string> Step keys in the order the platform was really called. */
    public array $calls = [];

    /** @var list<string> Step keys `reconcile()` was asked about. */
    public array $reconciled = [];

    /** @var array<string, list<StepResult|Throwable|Closure>> */
    private array $script = [];

    /** @var (Closure(Step, PublishRequest, Checkpoint): (StepResult|null))|null */
    public ?Closure $reconcileUsing = null;

    public ?TokenSet $refreshTo = null;

    public ?Throwable $refreshError = null;

    public int $refreshes = 0;

    public int $textMax = 280;

    public int $mediaMax = 4;

    public bool $threads = true;

    public function __construct(private string $platform = 'x') {}

    /**
     * Queue answers for a step, used one per call; after that the default (success).
     */
    public function on(string $step, StepResult|Throwable|Closure ...$answers): static
    {
        $this->script[$step] = [...($this->script[$step] ?? []), ...array_values($answers)];

        return $this;
    }

    /**
     * How many times the platform was really called for a step.
     */
    public function count(string $step): int
    {
        return count(array_keys($this->calls, $step, true));
    }

    public function manifest(): Manifest
    {
        return new Manifest(
            definition: app(ConnectorCatalog::class)->get($this->platform),
            postTypes: [new PostType('feed', 'Post', textMax: $this->textMax, textRequired: true, mediaMax: $this->mediaMax)],
            features: ['thread' => $this->threads],
        );
    }

    public function auth(): AuthFlow
    {
        return $this;
    }

    public function health(ChannelContext $ctx): ChannelProfile
    {
        return new ChannelProfile(externalId: $ctx->channel->external_id, name: $ctx->channel->name);
    }

    public function inputRules(): array
    {
        return [];
    }

    public function start(ConnectAttempt $attempt): ConnectChallenge
    {
        return ConnectChallenge::none();
    }

    public function finish(ConnectAttempt $attempt, array $callback): array
    {
        return [];
    }

    public function refresh(ChannelContext $ctx): TokenSet
    {
        $this->refreshes++;

        if ($this->refreshError !== null) {
            throw $this->refreshError;
        }

        return $this->refreshTo ?? new TokenSet(accessToken: 'refreshed-token', refreshable: true);
    }

    public function revoke(ChannelContext $ctx): void {}

    public function channelLimits(ChannelContext $ctx): array
    {
        return [];
    }

    public function plan(PublishRequest $request): StepPlan
    {
        $steps = [];

        foreach ($request->media as $index => $media) {
            if ($media->isVideo()) {
                throw new NotImplementedYet('Fake', 'publishing video');
            }

            $steps[] = new Step("media:{$index}:upload", repeatable: true);
        }

        $steps[] = new Step('publish', repeatable: false);

        foreach (array_keys((array) ($request->options['chain'] ?? [])) as $index) {
            $steps[] = new Step('thread:'.($index + 1), repeatable: false);
        }

        return new StepPlan(...$steps);
    }

    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult
    {
        $this->calls[] = $step->key;

        $answer = isset($this->script[$step->key]) ? array_shift($this->script[$step->key]) : null;

        if ($answer instanceof Closure) {
            $answer = $answer($step, $request, $ctx, $done);
        }

        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer ?? $this->succeed($step, $request, $done);
    }

    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult
    {
        $this->reconciled[] = $step->key;

        return $this->reconcileUsing === null ? null : ($this->reconcileUsing)($step, $request, $done);
    }

    public function delete(string $externalId, ChannelContext $ctx): void {}

    public function resources(string $kind, ChannelContext $ctx, array $params = []): array
    {
        return [];
    }

    /**
     * What a step answers when everything goes well.
     */
    public function succeed(Step $step, PublishRequest $request, Checkpoint $done): StepResult
    {
        if (str_starts_with($step->key, 'media:')) {
            return StepResult::done(['id' => 'file-'.$step->key]);
        }

        $parts = count((array) ($request->options['chain'] ?? []));
        $number = $step->key === 'publish' ? 0 : (int) substr($step->key, 7);
        $data = ['id' => "ext-{$request->idempotencyKey}-{$number}", 'reply_to' => $number === 0 ? null : ($done->get($number === 1 ? 'publish' : 'thread:'.($number - 1))['id'] ?? 'MISSING')];

        return $number < $parts
            ? StepResult::done($data)
            : StepResult::published("ext-{$request->idempotencyKey}-0", "https://fake.example/{$request->idempotencyKey}", $data);
    }
}
