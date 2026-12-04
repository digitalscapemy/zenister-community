<?php

namespace App\Enums;

/**
 * Where a post stands. Never set by hand: it is derived from the post's
 * targets by SettlePost. Values and rules: the product spec section 7.3.
 */
enum PostStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Publishing = 'publishing';
    case Published = 'published';
    case Partial = 'partial';
    case Failed = 'failed';

    /**
     * The status a set of target statuses adds up to.
     *
     * Targets still in draft are ignored once another target has left
     * draft, except that a draft next to scheduled ones counts as
     * scheduled (PRODUCT 7.3).
     *
     * @param  iterable<PostTargetStatus>  $targets
     */
    public static function derive(iterable $targets): self
    {
        $running = $waiting = $published = $failed = 0;

        foreach ($targets as $status) {
            match (true) {
                $status->isRunning() => $running++,
                $status === PostTargetStatus::Scheduled, $status === PostTargetStatus::Queued => $waiting++,
                $status->isPublished() => $published++,
                $status === PostTargetStatus::Failed => $failed++,
                default => null,
            };
        }

        return match (true) {
            $running > 0 => self::Publishing,
            $waiting > 0 => self::Scheduled,
            $published > 0 && $failed > 0 => self::Partial,
            $published > 0 => self::Published,
            $failed > 0 => self::Failed,
            default => self::Draft,
        };
    }

    /**
     * The statuses this one may move to. `published` is final.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Draft => [self::Scheduled],
            // Straight to an end state: the last waiting target was moved back to draft.
            self::Scheduled => [self::Draft, self::Publishing, self::Published, self::Partial, self::Failed],
            // Back to scheduled: a target was held, or waits for its own later time.
            self::Publishing => [self::Scheduled, self::Published, self::Partial, self::Failed],
            // Retry, or the failed target was taken back to draft.
            self::Partial => [self::Scheduled, self::Publishing, self::Published],
            self::Failed => [self::Scheduled, self::Publishing, self::Draft],
            self::Published => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Scheduled => 'Scheduled',
            self::Publishing => 'Publishing',
            self::Published => 'Published',
            self::Partial => 'Partly failed',
            self::Failed => 'Failed',
        };
    }
}
