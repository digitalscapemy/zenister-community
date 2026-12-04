<?php

namespace App\Enums;

/**
 * Where a batch is. See docs/DATA-MODEL.md section 3.5.
 */
enum BatchStatus: string
{
    /** Rows can be added, edited and scheduled. */
    case Ready = 'ready';

    /** A scheduling run is turning rows into posts. */
    case Scheduling = 'scheduling';

    /** Every row became a post. */
    case Completed = 'completed';

    /** A scheduling run stopped on an error of ours; it can be resumed. */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Ready => 'Draft',
            self::Scheduling => 'Scheduling',
            self::Completed => 'Scheduled',
            self::Failed => 'Stopped',
        };
    }
}
