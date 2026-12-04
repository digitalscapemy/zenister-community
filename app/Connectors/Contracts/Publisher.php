<?php

namespace App\Connectors\Contracts;

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\Checkpoint;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PublishRequest;
use App\Connectors\Runtime\Step;
use App\Connectors\Runtime\StepPlan;
use App\Connectors\Runtime\StepResult;

/**
 * Publishing to a platform, as resumable steps. See docs/ARCHITECTURE.md
 * sections 4.1 and 5.3.
 *
 * The engine calls `plan()` once, then `run()` for each step in order,
 * saving the Checkpoint after every `StepResult::done()`. It refreshes
 * tokens, waits, retries and records; the publisher only talks to the
 * platform.
 */
interface Publisher
{
    /**
     * Limits that depend on the account, not the platform (Mastodon's
     * `max_characters`, X Premium). `text_max` replaces the post type's
     * default. No IO: read them from the channel's metadata.
     *
     * @return array<string, mixed>
     */
    public function channelLimits(ChannelContext $ctx): array;

    /**
     * The steps for one target. Pure: no IO, and the same request always
     * gives the same step keys.
     *
     * @throws ConnectorException NotImplementedYet when the request needs something the connector cannot do yet.
     */
    public function plan(PublishRequest $request): StepPlan;

    /**
     * Run ONE step.
     *
     * @throws ConnectorException
     */
    public function run(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): StepResult;

    /**
     * A non-repeatable step ended without an answer (worker died, timeout):
     * ask the platform whether it happened. The step's own result = it did;
     * `StepResult::absent()` = it certainly did not (safe to run);
     * null = cannot tell (the engine fails the target instead of risking a
     * second post). The step's payload carries `started_at` (ISO 8601): when
     * the engine first started the step.
     *
     * @throws ConnectorException
     */
    public function reconcile(Step $step, PublishRequest $request, ChannelContext $ctx, Checkpoint $done): ?StepResult;

    /**
     * Delete a published post by the ID `StepResult::published()` returned.
     *
     * @throws ConnectorException
     */
    public function delete(string $externalId, ChannelContext $ctx): void;

    /**
     * Dynamic choices for the composer (boards, playlists, categories).
     *
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     *
     * @throws ConnectorException
     */
    public function resources(string $kind, ChannelContext $ctx, array $params = []): array;
}
