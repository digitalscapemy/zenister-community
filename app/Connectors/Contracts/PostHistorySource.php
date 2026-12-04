<?php

namespace App\Connectors\Contracts;

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use App\Connectors\Runtime\PostPage;

/**
 * A MetricsSource that can also list every post of the account, back to the
 * first one, including posts made outside Zenister. The full history sync
 * (App\Actions\Insights\SyncChannelPosts) pages through it once and then
 * only reads the newest page; the numbers of each post come from
 * `postMetrics()`.
 *
 * Stateless and no database work, like every connector part.
 */
interface PostHistorySource extends MetricsSource
{
    /**
     * One page of the account's posts, newest first. `$cursor` is the
     * `next` of the previous page, null for the newest page.
     *
     * @throws ConnectorException
     */
    public function listPosts(ChannelContext $ctx, ?string $cursor = null): PostPage;
}
