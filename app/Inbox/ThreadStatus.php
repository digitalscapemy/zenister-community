<?php

namespace App\Inbox;

/**
 * Where a conversation stands for the team. A new inbound message opens a
 * done conversation again.
 */
enum ThreadStatus: string
{
    case Open = 'open';
    case Done = 'done';
}
