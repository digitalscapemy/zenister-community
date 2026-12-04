<?php

namespace App\Flows\Contracts;

use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;

/**
 * A connector that can comment on a post it published. The "add a first
 * comment" action needs it; a connector without it makes that action fail
 * with a sentence saying the platform is not supported.
 */
interface CommentsOnPosts
{
    /**
     * Comment on a published post, as the channel itself.
     *
     * @param  string  $externalId  The ID `StepResult::published()` returned.
     * @return string The comment's ID on the platform.
     *
     * @throws ConnectorException
     */
    public function commentOnPost(string $externalId, string $text, ChannelContext $ctx): string;
}
