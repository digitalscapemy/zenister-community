<?php

namespace App\Connectors\Runtime;

/**
 * How long one run of a chunked upload step may keep sending.
 *
 * A worker must not hold a target longer than its lease, so a publisher
 * that sends a large file opens a window, sends chunks while it is `open()`
 * and then answers `StepResult::wait()`: the engine runs the same step
 * again and the upload goes on from the offset the platform reports.
 * Numbers in config/publishing.php (`upload`).
 */
final class UploadWindow
{
    private float $closesAt;

    public function __construct()
    {
        $this->closesAt = microtime(true) + max(0, (int) config('publishing.upload.slice_seconds', 25));
    }

    public function open(): bool
    {
        return microtime(true) < $this->closesAt;
    }

    /**
     * Bytes per chunk: the platform's own default unless config overrides it.
     */
    public static function chunkBytes(int $default): int
    {
        $override = config('publishing.upload.chunk_bytes');

        return is_numeric($override) && (int) $override > 0 ? (int) $override : $default;
    }

    /**
     * Seconds one chunk may take before the request is given up.
     */
    public static function chunkTimeout(): int
    {
        return max(5, (int) config('publishing.upload.chunk_timeout', 60));
    }
}
