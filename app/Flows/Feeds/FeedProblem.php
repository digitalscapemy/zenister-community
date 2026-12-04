<?php

namespace App\Flows\Feeds;

use RuntimeException;

/**
 * A feed could not be read. The message is a sentence that is safe to show
 * to a member.
 */
final class FeedProblem extends RuntimeException {}
