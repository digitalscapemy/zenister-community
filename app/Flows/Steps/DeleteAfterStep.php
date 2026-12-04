<?php

namespace App\Flows\Steps;

use App\Actions\Engine\RefreshChannelToken;
use App\Actions\Engine\SettlePost;
use App\Audit\Audit;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Enums\PostTargetStatus;
use App\Flows\TriggerContext;
use Carbon\CarbonImmutable;

/**
 * "Delete the post later": takes the published post down from the platform
 * through the connector's `delete`, some hours after it went out or on a
 * date. The target becomes `removed`; the post stays in Zenister.
 *
 * Safe to run twice: a target that is already removed is left alone.
 */
class DeleteAfterStep implements Step
{
    use FindsTarget;

    public function __construct(
        private ConnectorRegistry $registry,
        private RefreshChannelToken $tokens,
        private SettlePost $settle,
    ) {}

    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        if (is_string($config['at'] ?? null)) {
            return CarbonImmutable::parse($config['at']);
        }

        return $this->publishedAt($context)->addHours((int) ($config['hours'] ?? 0));
    }

    public function run(StepInput $input): array
    {
        $target = $this->target($input);
        $output = ['post_id' => $target->post_id, 'target_id' => $target->id];

        if ($target->status === PostTargetStatus::Removed) {
            return [...$output, 'already_removed' => true];
        }

        if ($target->status !== PostTargetStatus::Published || $target->external_id === null) {
            throw new StepFailed('not_published', 'The post is not published on this channel any more.');
        }

        $publisher = $this->registry->publisher($target->platform);
        $manifest = $this->registry->has($target->platform) ? $this->registry->get($target->platform)->manifest() : null;

        if ($publisher === null || ! ($manifest->features['deletePost'] ?? false)) {
            $name = $manifest->definition->name ?? $target->platform;

            throw new StepFailed('not_supported', "Zenister cannot delete posts on {$name}.");
        }

        try {
            $publisher->delete($target->external_id, $this->tokens->freshContext($target->channel));
        } catch (ConnectorException $e) {
            throw new StepFailed('platform_error', $e->getMessage(), $output, $e->isRetryable());
        }

        $target->transitionTo(PostTargetStatus::Removed, ['removed_at' => now()]);
        $this->settle->handle($target->post_id);

        Audit::system('post.target.removed', $target->post, ['channel_id' => $target->channel_id, 'flow_id' => $input->flow->id], $input->team, $target->channel->name);

        return $output;
    }
}
