<?php

namespace App\Flows\Steps;

use App\Flows\TriggerContext;
use App\Models\PostTarget;
use Carbon\CarbonImmutable;

/**
 * For the actions that work on the post that set the flow off.
 */
trait FindsTarget
{
    /**
     * The target (a post on one channel) the run is about, inside the
     * run's workspace, with its post and channel.
     *
     * @throws StepFailed
     */
    protected function target(StepInput $input): PostTarget
    {
        $id = $input->context->ref('target_id');

        $target = $id === null ? null : PostTarget::query()
            ->where('team_id', $input->team->id)
            ->with(['post', 'channel'])
            ->find($id);

        if ($target === null) {
            throw new StepFailed('post_gone', 'The post no longer exists.');
        }

        return $target;
    }

    /**
     * When the post went out, as the trigger recorded it.
     */
    protected function publishedAt(TriggerContext $context): CarbonImmutable
    {
        $at = $context->fact('published_at');

        return is_string($at) ? CarbonImmutable::parse($at) : CarbonImmutable::now();
    }
}
