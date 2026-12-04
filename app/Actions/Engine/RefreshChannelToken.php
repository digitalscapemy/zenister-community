<?php

namespace App\Actions\Engine;

use App\Connectors\Exceptions\AuthExpired;
use App\Connectors\Exceptions\TransientError;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ChannelContexts;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\ConnectorRegistry;
use App\Connectors\Runtime\ErrorKind;
use App\Enums\ChannelStatus;
use App\Models\Channel;
use App\Models\ChannelCredential;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Refresh one channel's token, under a lock on its credentials row so two
 * workers never spend the same refresh token (X's are single use). See
 * docs/ARCHITECTURE.md section 5.7.
 *
 * Channels connected from one sign-in hold copies of the same tokens
 * (several LinkedIn Pages, Tumblr blogs, Google locations). They are locked
 * together and all get the new tokens in the same transaction, so a
 * refresh token that rotates never stays behind in a sibling. A refresh the
 * platform refuses for good is true for all of them as well.
 *
 * Only a refresh the platform refuses for good (AuthExpired) turns the
 * channel into "needs reconnect". A timeout, a 5xx or a rate limit leaves
 * the channel as it is and is tried again later with a growing delay.
 */
class RefreshChannelToken
{
    /** Outcomes of `handle()`. */
    public const REFRESHED = 'refreshed';

    public const SKIPPED = 'skipped';

    public const RETRY_LATER = 'retry_later';

    public const RECONNECT_REQUIRED = 'reconnect_required';

    /** Longest wait between attempts after temporary failures. */
    private const MAX_BACKOFF_SECONDS = 3600;

    public function __construct(
        private ConnectorRegistry $registry,
        private ChannelContexts $contexts,
    ) {}

    /**
     * @param  bool  $force  Refresh even when the planned refresh time has not come (the token was just rejected).
     */
    public function handle(Channel $channel, bool $force = false): string
    {
        return DB::transaction(function () use ($channel, $force) {
            // This channel's row and those of its siblings (the same tokens, stored once per channel).
            $group = $this->contexts->lockGroup($channel->id);
            $credential = $group->firstWhere('channel_id', $channel->id);
            $channel->refresh();

            if ($credential === null || ! $credential->refreshable || $channel->status === ChannelStatus::Disconnected) {
                return self::SKIPPED;
            }

            // Someone else refreshed while this worker waited for the lock.
            if (! $force && $credential->next_refresh_at !== null && $credential->next_refresh_at->isFuture()
                && ! ChannelContexts::tokens($credential)->isExpired()) {
                return self::SKIPPED;
            }

            $connector = $this->registry->get($channel->platform);

            try {
                $tokens = $connector->auth()->refresh($this->contexts->for($channel, $credential));
            } catch (ConnectorException $e) {
                return $this->failed($channel, $credential, $e, $group);
            }

            // Every sibling gets the new tokens in this same transaction: none keeps a refresh token that was just spent.
            $this->contexts->share($this->contexts->store($channel, $tokens, $connector->manifest()), $group);

            return self::REFRESHED;
        });
    }

    /**
     * A context whose token is valid right now: refreshes first when the
     * stored token has expired.
     *
     * @throws ConnectorException AuthExpired when the channel needs a reconnect; TransientError when the refresh could not be done yet.
     */
    public function freshContext(Channel $channel): ChannelContext
    {
        $credential = $channel->credential()->first();

        if ($credential !== null && $credential->refreshable && ChannelContexts::tokens($credential)->isExpired()) {
            $outcome = $this->handle($channel);
            $credential = $channel->credential()->first();

            if ($outcome === self::RECONNECT_REQUIRED) {
                throw new AuthExpired($channel->last_health_error ?? 'This connection has expired. Reconnect the channel.', $channel->status_reason ?? 'token_revoked');
            }

            if ($outcome !== self::REFRESHED && ($credential === null || ChannelContexts::tokens($credential)->isExpired())) {
                throw new TransientError($credential->last_refresh_error ?? 'The connection could not be refreshed yet. It will be tried again.');
            }
        }

        return $this->contexts->for($channel, $credential);
    }

    /**
     * @param  Collection<int, ChannelCredential>  $group  The channel's credential and its siblings': what failed, failed for the tokens they share.
     */
    private function failed(Channel $channel, ChannelCredential $credential, ConnectorException $e, Collection $group): string
    {
        $failures = $credential->refresh_failures + 1;

        if ($e->kind === ErrorKind::Auth) {
            foreach ($group as $member) {
                $member->forceFill([
                    'refresh_failures' => $failures,
                    'last_refresh_error' => $e->getMessage(),
                    'next_refresh_at' => null,
                ])->save();
            }

            $channel->markReconnectRequired($e->reason ?? 'token_revoked', $e->getMessage());

            // The siblings hold the same dead tokens: they need the same reconnect.
            Channel::query()
                ->whereKey($group->pluck('channel_id')->reject(fn (string $id) => $id === $channel->id)->values()->all())
                ->get()
                ->each(fn (Channel $sibling) => $sibling->markReconnectRequired($e->reason ?? 'token_revoked', $e->getMessage()));

            return self::RECONNECT_REQUIRED;
        }

        $delay = $e->retryAfter ?? min(self::MAX_BACKOFF_SECONDS, 60 * (2 ** min($failures, 6)));

        // Every copy backs off, so the sweep does not try the same tokens once per sibling.
        foreach ($group as $member) {
            $member->forceFill([
                'refresh_failures' => $failures,
                'last_refresh_error' => $e->getMessage(),
                'next_refresh_at' => now()->addSeconds($delay),
            ])->save();
        }

        return self::RETRY_LATER;
    }
}
