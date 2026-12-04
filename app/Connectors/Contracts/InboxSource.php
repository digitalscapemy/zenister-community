<?php

namespace App\Connectors\Contracts;

use App\Connectors\Inbox\InboxAction;
use App\Connectors\Inbox\InboxKind;
use App\Connectors\Inbox\InboxManifest;
use App\Connectors\Inbox\InboxPage;
use App\Connectors\Inbox\InboxSent;
use App\Connectors\Inbox\InboxTarget;
use App\Connectors\Runtime\ChannelContext;
use App\Connectors\Runtime\ConnectorException;
use Carbon\CarbonImmutable;

/**
 * Reading and answering what people write to a channel: comments, direct
 * messages, reviews and mentions. See docs/ARCHITECTURE.md sections 4.1
 * and 7.1.
 *
 * Like a Publisher, the source only talks to the platform. Storing,
 * de-duplicating, scheduling the next pull and refreshing tokens is the
 * inbox's work (App\Actions\Inbox).
 *
 * What a platform offers is declared in `Manifest::$inbox`; a kind or an
 * action that is not declared there is never asked for.
 */
interface InboxSource
{
    /**
     * Kinds and actions. The same object the connector puts in its manifest.
     */
    public function inboxManifest(): InboxManifest;

    /**
     * Messages of one kind, newest state. Returning a message that was
     * returned before is fine: it is stored once.
     *
     * @param  CarbonImmutable  $since  Nothing older than this is wanted.
     * @param  array<string, mixed>  $cursor  What the last pull of this kind returned as its cursor.
     *
     * @throws ConnectorException
     */
    public function inboxPull(ChannelContext $ctx, InboxKind $kind, CarbonImmutable $since, array $cursor = []): InboxPage;

    /**
     * Send a reply on the platform.
     *
     * @throws ConnectorException
     */
    public function inboxReply(ChannelContext $ctx, InboxTarget $to, string $text): InboxSent;

    /**
     * Like, hide or delete one message.
     *
     * @return array<string, mixed> Values to remember with the message (the ID of a like, to take it back).
     *
     * @throws ConnectorException
     */
    public function inboxAct(ChannelContext $ctx, InboxTarget $item, InboxAction $action): array;
}
