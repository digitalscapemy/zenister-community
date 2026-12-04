<?php

namespace App\Flows;

/**
 * Whether a flow reacts to its trigger. Stored in `flows.status`.
 */
enum FlowStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    /** Paused by Zenister after runs kept failing. A member switches it back on. */
    case Errored = 'errored';
}
