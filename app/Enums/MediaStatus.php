<?php

namespace App\Enums;

/**
 * Where a media file is in its life. See docs/API.md section 4.4.
 */
enum MediaStatus: string
{
    /** The upload session is open; the file is not in storage yet. */
    case AwaitingUpload = 'awaiting_upload';

    /** In storage, being checked and given a thumbnail. */
    case Processing = 'processing';

    /** Checked and usable in a post. */
    case Ready = 'ready';

    /** Refused or broken; `error_code` says why. The file is gone. */
    case Failed = 'failed';
}
