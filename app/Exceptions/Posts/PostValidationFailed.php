<?php

namespace App\Exceptions\Posts;

use App\Posts\ValidationReport;
use Symfony\Component\HttpFoundation\Response;

/**
 * The post does not fit at least one of its channels, so it cannot be
 * scheduled or published (422). The report says what is wrong, per channel.
 */
class PostValidationFailed extends PostException
{
    public function __construct(public readonly ValidationReport $report)
    {
        parent::__construct($report->summary());
    }

    public function errorCode(): string
    {
        return 'preflight_failed';
    }

    public function status(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }

    public function context(): array
    {
        return ['validation' => $this->report->toArray()];
    }
}
