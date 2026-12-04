<?php

namespace App\Entitlements;

/**
 * What one run of PlanEnforcement changed in a workspace.
 */
final class PlanEnforcementResult
{
    /** @var list<string> Channels paused because the plan has no room for them. */
    public array $channelsPaused = [];

    /** @var list<string> Channels paused for the plan before that are active again. */
    public array $channelsResumed = [];

    /** @var list<string> Flows that were switched off. */
    public array $flowsSwitchedOff = [];

    /** Scheduled posts (one per channel) now waiting for the plan to have room. */
    public int $postsHeld = 0;

    /** Posts that were waiting for the plan and are scheduled again. */
    public int $postsReleased = 0;

    public function changed(): bool
    {
        return $this->channelsPaused !== [] || $this->channelsResumed !== [] || $this->flowsSwitchedOff !== []
            || $this->postsHeld > 0 || $this->postsReleased > 0;
    }

    /**
     * @return array{channels_paused: list<string>, channels_resumed: list<string>, flows_switched_off: list<string>, posts_held: int, posts_released: int}
     */
    public function toArray(): array
    {
        return [
            'channels_paused' => $this->channelsPaused,
            'channels_resumed' => $this->channelsResumed,
            'flows_switched_off' => $this->flowsSwitchedOff,
            'posts_held' => $this->postsHeld,
            'posts_released' => $this->postsReleased,
        ];
    }
}
