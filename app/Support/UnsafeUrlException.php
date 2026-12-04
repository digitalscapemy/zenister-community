<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * An address SafeHttp refuses to call. The message is safe to show.
 */
class UnsafeUrlException extends InvalidArgumentException {}
