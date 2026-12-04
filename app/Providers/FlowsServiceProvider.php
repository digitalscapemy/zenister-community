<?php

namespace App\Providers;

use App\Flows\Contracts\InboxGateway;
use App\Inbox\FlowsGateway;
use App\Listeners\TriggerFlows;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Wires Flows to its neighbour, the Inbox.
 *
 * Posts reach Flows through event discovery (App\Listeners\TriggerFlows).
 * The Inbox reaches it through two things that are set up here:
 * - `InboxGateway` is bound to the Inbox's own gateway (App\Inbox\FlowsGateway);
 *   `App\Flows\Inbox\MissingInbox` is the stand-in for a build without an Inbox;
 * - `App\Events\Inbox\MessageReceived` is listened for by name, so nothing
 *   breaks while that class does not exist.
 */
class FlowsServiceProvider extends ServiceProvider
{
    /** The Inbox event Flows listens for: public `teamId`, `threadId`, `messageId`. */
    public const INBOX_EVENT = 'App\\Events\\Inbox\\MessageReceived';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bindIf(InboxGateway::class, FlowsGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(self::INBOX_EVENT, [TriggerFlows::class, 'handleInboxEvent']);
    }
}
