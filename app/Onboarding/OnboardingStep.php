<?php

namespace App\Onboarding;

/**
 * The guided start, in order. `Done` is the closing card; after it the
 * guide is finished and not shown again.
 */
enum OnboardingStep: string
{
    case Workspace = 'workspace';
    case Channel = 'channel';
    case Post = 'post';
    case Done = 'done';

    public function next(): self
    {
        return match ($this) {
            self::Workspace => self::Channel,
            self::Channel => self::Post,
            self::Post, self::Done => self::Done,
        };
    }
}
