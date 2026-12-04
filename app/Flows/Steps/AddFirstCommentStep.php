<?php

namespace App\Flows\Steps;

use App\Actions\Engine\RefreshChannelToken;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\ErrorKind;
use App\Enums\PostTargetStatus;
use App\Flows\Contracts\CommentsOnPosts;
use App\Flows\TriggerContext;
use Carbon\CarbonImmutable;

/**
 * "Add a first comment" on the post that just went out, as the channel
 * itself. Works on the platforms whose connector implements
 * App\Flows\Contracts\CommentsOnPosts.
 */
class AddFirstCommentStep implements Step
{
    use FindsTarget;

    public function __construct(
        private ConnectorRegistry $registry,
        private RefreshChannelToken $tokens,
    ) {}

    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        return null;
    }

    public function run(StepInput $input): array
    {
        $target = $this->target($input);

        if ($target->status !== PostTargetStatus::Published || $target->external_id === null) {
            throw new StepFailed('not_published', 'The post is not on the platform any more.');
        }

        $connector = $this->registry->has($target->platform) ? $this->registry->get($target->platform) : null;

        if (! $connector instanceof CommentsOnPosts) {
            $name = $connector?->manifest()->definition->name ?? $target->platform;

            throw new StepFailed('not_supported', "Zenister cannot add a first comment on {$name}.");
        }

        $text = $input->render('text');

        if ($text === '') {
            throw new StepFailed('empty_text', 'The comment was empty: every variable in it was empty.');
        }

        try {
            $id = $connector->commentOnPost($target->external_id, $text, $this->tokens->freshContext($target->channel));
        } catch (ConnectorException $e) {
            // Only a refusal that says "later" is tried again: after a timeout
            // nobody knows whether the comment went out, and it is never said twice.
            throw new StepFailed(
                $e->kind === ErrorKind::Unsupported ? 'not_supported' : 'platform_error',
                $e->getMessage(),
                ['post_id' => $target->post_id, 'target_id' => $target->id],
                $e->kind === ErrorKind::RateLimited,
            );
        }

        return ['comment_id' => $id, 'post_id' => $target->post_id, 'target_id' => $target->id];
    }
}
