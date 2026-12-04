<?php

namespace App\Mcp\Support;

use RuntimeException;

/**
 * A tool call that cannot be carried out as asked. An expected outcome: it
 * becomes a tool result with `isError: true` and a problem object the agent
 * can act on (`code`, `status`, `detail`, plus the fields in `$extra`).
 * Codes follow docs/API.md section 2.
 */
class ToolError extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $problem,
        string $detail,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($detail);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->problem,
            'status' => $this->status,
            'detail' => $this->getMessage(),
            ...$this->extra,
        ];
    }
}
