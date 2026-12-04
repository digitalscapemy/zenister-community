<?php

namespace App\Batch;

use App\Enums\BatchRowStatus;

/**
 * What RowChecker found out about one row.
 */
final readonly class RowResult
{
    /**
     * @param  list<array{severity: string, code: string, field: string, message: string, channel_id: string|null}>  $issues
     * @param  array<string, mixed>  $input  The row as input for App\Actions\Posts\SavePost.
     * @param  string|null  $at  The wall clock time it goes out, "2026-12-01T09:00", in the batch's timezone.
     * @param  list<string>  $pendingLinks  Media links that still have to be imported.
     * @param  array<string, int>  $targetsByMonth  Quota month ("2026-12-01") => how many posts the row uses in it.
     */
    public function __construct(
        public array $issues,
        public array $input = [],
        public ?string $at = null,
        public array $pendingLinks = [],
        public array $targetsByMonth = [],
    ) {}

    public function valid(): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue['severity'] === 'error') {
                return false;
            }
        }

        return true;
    }

    public function status(): BatchRowStatus
    {
        return $this->valid() ? BatchRowStatus::Valid : BatchRowStatus::Invalid;
    }
}
