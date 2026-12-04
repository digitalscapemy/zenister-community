<?php

namespace App\Enums;

/**
 * Where a platform's app review stands (`connectors.review_status`).
 */
enum ConnectorReviewStatus: string
{
    case NotRequired = 'not_required';
    case NotSubmitted = 'not_submitted';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::NotRequired => 'Not required',
            self::NotSubmitted => 'Not submitted',
            self::InReview => 'In review',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
