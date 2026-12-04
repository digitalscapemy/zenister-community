<?php

namespace App\Enums;

/**
 * Where one row of a batch is.
 */
enum BatchRowStatus: string
{
    /** Passes every check; "Schedule" will take it. */
    case Valid = 'valid';

    /** Something has to be fixed first. The issues say what. */
    case Invalid = 'invalid';

    /** Taken on by a scheduling run, waiting for its turn. */
    case Queued = 'queued';

    /** It became a post (`post_id`). Final. */
    case Scheduled = 'scheduled';

    /** A scheduling run could not turn it into a post. The issues say why. */
    case Failed = 'failed';

    /**
     * Whether the row can still be edited or removed.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Valid, self::Invalid, self::Failed], true);
    }
}
