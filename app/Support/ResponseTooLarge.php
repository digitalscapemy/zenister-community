<?php

namespace App\Support;

use RuntimeException;

/**
 * A response SafeHttp stopped reading because it was larger than the
 * caller allows. Reaches callers as the cause of a ConnectionException;
 * see `SafeHttp::tooLarge()`.
 */
class ResponseTooLarge extends RuntimeException {}
