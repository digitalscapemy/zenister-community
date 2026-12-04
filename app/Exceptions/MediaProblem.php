<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A media request that cannot be carried out: an upload session that has
 * closed, parts that are missing, a file that is still needed by a post.
 * An expected outcome, not a bug: it is not reported, and it renders as a
 * problem document with a code from the API error catalogue.
 */
class MediaProblem extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context  Fields added to the JSON body.
     */
    public function __construct(
        public readonly string $problem,
        string $message,
        public readonly int $status = Response::HTTP_UNPROCESSABLE_ENTITY,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    /**
     * The upload session is not open (any more).
     */
    public static function invalidState(string $current, string $message): self
    {
        return new self('invalid_state', $message, Response::HTTP_CONFLICT, [
            'current_status' => $current,
            'allowed_statuses' => ['awaiting_upload'],
        ]);
    }

    public static function uploadIncomplete(string $message): self
    {
        return new self('upload_incomplete', $message);
    }

    public static function inUse(): self
    {
        return new self(
            'resource_in_use',
            'This file is attached to a scheduled post. Remove it from the post first.',
            Response::HTTP_CONFLICT,
            ['used_by' => ['post']],
        );
    }

    /**
     * Expected outcome; keep it out of the logs.
     */
    public function report(): void
    {
        //
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'type' => 'https://zenister.ai/problems/'.$this->problem,
            'title' => ucfirst(str_replace('_', ' ', $this->problem)),
            'status' => $this->status,
            'detail' => $this->getMessage(),
            'code' => $this->problem,
            ...$this->context,
        ], $this->status, ['Content-Type' => 'application/problem+json']);
    }
}
