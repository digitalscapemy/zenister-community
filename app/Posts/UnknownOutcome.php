<?php

namespace App\Posts;

use RuntimeException;

/**
 * A step that must not run twice was started, no answer was recorded, and
 * the platform cannot say whether it happened. The target fails and waits
 * for a person: one late post is better than two.
 */
final class UnknownOutcome extends RuntimeException {}
