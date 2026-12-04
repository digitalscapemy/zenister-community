<?php

namespace App\Enums;

/**
 * Where one target (a post for one channel) stands. Stored in
 * `post_targets.status`. Values and transitions: the product spec sections
 * 7.1 and 7.2, with who moves them in docs/ARCHITECTURE.md section 5.4.
 *
 * `queued` and `processing` are engine detail: people and API clients see
 * them as `scheduled` and `publishing` (see `publicValue()`).
 *
 * "Held" is not a status. A held target stays `scheduled` and carries a
 * `hold_reason` (App\Enums\HoldReason).
 */
enum PostTargetStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Queued = 'queued';
    case Publishing = 'publishing';
    case Processing = 'processing';
    case Retrying = 'retrying';
    case Published = 'published';
    case Failed = 'failed';
    case Removed = 'removed';

    /**
     * The statuses this one may move to.
     *
     * One addition to PRODUCT 7.2: `publishing -> scheduled`. Owner decision
     * 6 says a channel that needs a reconnect holds its posts instead of
     * failing them, and that can be discovered in the middle of a publish.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Draft => [self::Scheduled],
            self::Scheduled => [self::Draft, self::Scheduled, self::Queued],
            // queued -> queued: the job was lost and the lease ran out. queued -> scheduled: held before it started.
            self::Queued => [self::Publishing, self::Queued, self::Scheduled],
            // publishing -> queued: the worker died and the lease ran out.
            self::Publishing => [self::Processing, self::Published, self::Retrying, self::Failed, self::Queued, self::Scheduled],
            self::Processing => [self::Queued, self::Published, self::Retrying, self::Failed],
            self::Retrying => [self::Queued, self::Publishing, self::Failed],
            self::Failed => [self::Scheduled, self::Draft],
            self::Published => [self::Removed],
            self::Removed => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /**
     * What people and API clients see.
     */
    public function publicValue(): string
    {
        return match ($this) {
            self::Queued => self::Scheduled->value,
            self::Processing => self::Publishing->value,
            default => $this->value,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Scheduled, self::Queued => 'Scheduled',
            self::Publishing, self::Processing => 'Publishing',
            self::Retrying => 'Retrying',
            self::Published => 'Published',
            self::Failed => 'Failed',
            self::Removed => 'Removed',
        };
    }

    /**
     * The dispatcher has it or a worker is on it: nobody may edit it now.
     */
    public function isInFlight(): bool
    {
        return in_array($this, [self::Queued, self::Publishing, self::Processing, self::Retrying], true);
    }

    /**
     * A worker is on it or will be again by itself (what makes a post "publishing").
     */
    public function isRunning(): bool
    {
        return in_array($this, [self::Publishing, self::Processing, self::Retrying], true);
    }

    /**
     * It went out. Nothing about it can change any more.
     */
    public function isPublished(): bool
    {
        return $this === self::Published || $this === self::Removed;
    }

    /**
     * It still holds a reservation against the monthly post limit that is
     * given back when it returns to draft or is deleted.
     */
    public function holdsReservation(): bool
    {
        return ! in_array($this, [self::Draft, self::Published, self::Removed], true);
    }

    /**
     * Content and time may still be changed.
     */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Scheduled, self::Failed], true);
    }
}
