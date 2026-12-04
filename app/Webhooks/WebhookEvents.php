<?php

namespace App\Webhooks;

use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Entitlements\Limit;
use App\Enums\MediaStatus;
use App\Enums\WebhookEndpointStatus;
use App\Jobs\DeliverWebhookJob;
use App\Models\BatchImport;
use App\Models\Channel;
use App\Models\InboxMessage;
use App\Models\InboxThread;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Team;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use ArrayObject;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one place the app says "this happened" to the outside world.
 *
 *     app(WebhookEvents::class)->channelDisconnected($channel, 'member');
 *     app(WebhookEvents::class)->emit($teamId, WebhookEventType::InsightsSynced, fn () => ['channel_id' => ...]);
 *
 * An event fans out to the endpoints of that workspace that are enabled and
 * asked for it: one `webhook_deliveries` row and one queued job each. The
 * row is written where the caller is (inside its transaction when it has
 * one), the job is queued after the commit.
 *
 * Endpoints are live or test, like API keys. An event about something made
 * with a test key (`livemode` false: a test post, its targets, its media)
 * goes to the test endpoints only; every other event goes to the live ones.
 *
 * Nothing here may break what it is called from: a failure is reported and
 * swallowed, and the caller goes on. Events that happen while an endpoint
 * is paused or disabled are not kept for later (docs/API.md section 5.5).
 */
class WebhookEvents
{
    public function __construct(private Entitlements $entitlements) {}

    /**
     * Send an event to every endpoint of the workspace that wants it.
     *
     * @param  (Closure(): array<string, mixed>)|array<string, mixed>  $data  The event's `data`. A closure is only run when an endpoint wants the event.
     * @param  (Closure(): list<string>)|list<string>  $channelIds  The channels the event is about, for endpoints that filter by channel.
     * @param  bool  $livemode  False for an event about something made with a test API key: only test endpoints get it.
     * @return string|null The event's ID (`evt_...`), or null when no endpoint wanted it.
     */
    public function emit(int $teamId, WebhookEventType $type, Closure|array $data, Closure|array $channelIds = [], bool $livemode = true): ?string
    {
        try {
            // Its own transaction (a savepoint inside the caller's), so a failure here cannot spoil the caller's.
            return DB::transaction(fn () => $this->fanOut($teamId, $type, $data, $channelIds, $livemode));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /*
    | Posts. Called by App\Listeners\SendPostWebhooks, from the events the
    | publishing engine already raises.
    */

    public function postEvent(WebhookEventType $type, string $postId, int $teamId): ?string
    {
        return $this->emit(
            $teamId,
            $type,
            function () use ($postId, $teamId) {
                $post = Post::query()->where('team_id', $teamId)->with('targets.channel')->find($postId);

                return $post === null ? [] : ['post' => WebhookPayloads::post($post)];
            },
            fn () => array_values(PostTarget::query()->where('team_id', $teamId)->where('post_id', $postId)->pluck('channel_id')->all()),
            $this->postIsLive($postId, $teamId),
        );
    }

    public function postTargetEvent(WebhookEventType $type, string $targetId, int $teamId): ?string
    {
        $find = fn () => PostTarget::query()->where('team_id', $teamId)->with('channel')->find($targetId);

        return $this->emit(
            $teamId,
            $type,
            function () use ($find) {
                $target = $find();

                return $target === null ? [] : ['post_target' => WebhookPayloads::target($target)];
            },
            function () use ($find) {
                $target = $find();

                return $target === null ? [] : [$target->channel_id];
            },
            $this->postIsLive((string) rescue(fn () => $find()?->post_id, '', false), $teamId),
        );
    }

    /**
     * A post made with a test API key (`posts.livemode` false) was never
     * really published: its events are for test endpoints.
     */
    private function postIsLive(string $postId, int $teamId): bool
    {
        return $postId === '' || rescue(
            fn () => Post::query()->where('team_id', $teamId)->whereKey($postId)->value('livemode') !== false,
            true,
            false,
        );
    }

    /*
    | Channels. Called from App\Actions\Channels and the Channel model.
    */

    public function channelConnected(Channel $channel, bool $reconnected): ?string
    {
        return $this->emit($channel->team_id, WebhookEventType::ChannelConnected, fn () => [
            'channel' => WebhookPayloads::channel($channel),
            // Connect links are not built yet.
            'connect_link_id' => null,
            'reconnected' => $reconnected,
        ], [$channel->id]);
    }

    public function channelReconnectRequired(Channel $channel, string $reason): ?string
    {
        return $this->emit($channel->team_id, WebhookEventType::ChannelReconnectRequired, fn () => [
            'channel' => WebhookPayloads::channel($channel),
            'reason' => $reason,
            'reconnect_url' => WebhookPayloads::reconnectUrl($channel),
        ], [$channel->id]);
    }

    /**
     * @param  string  $initiatedBy  `member`, `api` or `platform`.
     */
    public function channelDisconnected(Channel $channel, string $initiatedBy = 'member'): ?string
    {
        return $this->emit($channel->team_id, WebhookEventType::ChannelDisconnected, fn () => [
            'channel' => WebhookPayloads::channel($channel),
            'initiated_by' => $initiatedBy,
        ], [$channel->id]);
    }

    /*
    | Inbox. Called by App\Listeners\SendInboxWebhooks (new conversations,
    | messages, failed replies) and App\Actions\Inbox\UpdateThread.
    */

    public function threadCreated(int $teamId, string $threadId): ?string
    {
        $find = fn () => InboxThread::query()->where('team_id', $teamId)->find($threadId);

        return $this->emit($teamId, WebhookEventType::ThreadCreated, function () use ($find) {
            $thread = $find();

            return $thread === null ? [] : ['thread' => WebhookPayloads::thread($thread)];
        }, function () use ($find) {
            $found = $find();

            return $found === null ? [] : [$found->channel_id];
        });
    }

    /**
     * @param  array<string, array{from: mixed, to: mixed}>  $changes  `status`, `assignee_member_id`, `snoozed_until`: only what changed.
     */
    public function threadUpdated(InboxThread $thread, array $changes): ?string
    {
        return $this->emit($thread->team_id, WebhookEventType::ThreadUpdated, fn () => [
            'thread' => WebhookPayloads::thread($thread),
            'changes' => $changes,
        ], [$thread->channel_id]);
    }

    /**
     * `message.received` for something a person wrote, `message.failed`
     * for a reply its platform refused.
     */
    public function messageEvent(WebhookEventType $type, int $teamId, string $messageId): ?string
    {
        $find = fn () => InboxMessage::query()->where('team_id', $teamId)->with(['thread', 'sender'])->find($messageId);

        return $this->emit($teamId, $type, function () use ($find) {
            $message = $find();

            return $message === null ? [] : [
                'message' => WebhookPayloads::message($message),
                'thread' => WebhookPayloads::thread($message->thread),
            ];
        }, function () use ($find) {
            $found = $find();

            return $found === null ? [] : [$found->channel_id];
        });
    }

    /*
    | Media. Called from App\Actions\Media\ProcessMedia, once a file is
    | ready to use or could not be processed.
    */

    public function mediaProcessed(Media $media): ?string
    {
        $type = match ($media->status) {
            MediaStatus::Ready => WebhookEventType::MediaReady,
            MediaStatus::Failed => WebhookEventType::MediaFailed,
            default => null,
        };

        if ($type === null) {
            return null;
        }

        return $this->emit($media->team_id, $type, fn () => ['media' => WebhookPayloads::media($media)], [], $media->livemode);
    }

    /*
    | Batch and Insights. Called when a round of batch scheduling ends
    | (ProcessBatchRows) and when the numbers of a channel were read
    | (SyncChannelInsights).
    */

    public function batchCompleted(BatchImport $batch): ?string
    {
        return $this->emit($batch->team_id, WebhookEventType::BatchCompleted, fn () => ['batch' => [
            'id' => $batch->id,
            'status' => $batch->status->value,
            'counts' => [
                'total' => (int) $batch->total_rows,
                'valid' => (int) $batch->valid_rows,
                'invalid' => (int) $batch->invalid_rows,
                'scheduled' => (int) $batch->scheduled_rows,
                'failed' => (int) $batch->failed_rows,
            ],
        ]]);
    }

    public function insightsSynced(Channel $channel, CarbonImmutable $at, int $postsUpdated): ?string
    {
        return $this->emit($channel->team_id, WebhookEventType::InsightsSynced, [
            'channel_id' => $channel->id,
            'synced_at' => $at->utc()->toIso8601ZuluString(),
            'posts_updated' => $postsUpdated,
        ], [$channel->id]);
    }

    /*
    | Plan. Called where a plan limit turns something away:
    | App\Entitlements\TeamEntitlements and the media upload.
    */

    /**
     * A plan limit was hit: something was refused because the workspace
     * used all it is allowed. Said once per limit and day, however many
     * requests run into it.
     *
     * The caller is about to throw, which rolls its transaction back, so
     * the event waits until no transaction can take it down with it.
     */
    public function usageLimitReached(int $teamId, Limit $limit, int $used, int $allowed): void
    {
        try {
            if (! Cache::add("webhooks:limit-reached:{$teamId}:{$limit->value}:".now()->utc()->format('Ymd'), true, now()->addDay())) {
                return;
            }

            /** @var ArrayObject<string, bool> $state */
            $state = new ArrayObject(['sent' => false]);

            $send = function () use ($state, $teamId, $limit, $used, $allowed) {
                if ($state['sent'] === true) {
                    return;
                }

                $state['sent'] = true;

                $this->emit($teamId, WebhookEventType::UsageLimitReached, fn () => [
                    'limit' => $limit->apiName(),
                    'used' => $used,
                    'allowed' => $allowed,
                    'upgrade_url' => WebhookPayloads::billingUrl($teamId),
                ]);
            };

            $this->outsideTransactions($send, $state);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Run `$send` once the transaction this is called in is over, however
     * it ends; right away when there is none. After a rollback inside
     * another transaction it waits for that one in the same way.
     *
     * @param  Closure(): void  $send
     * @param  ArrayObject<string, bool>  $state  `sent`: set by `$send` once it ran.
     */
    private function outsideTransactions(Closure $send, ArrayObject $state): void
    {
        // Runs now when no transaction is open, else when the outermost one commits.
        DB::afterCommit($send);

        if ($state['sent'] !== true) {
            // `$send` runs once, whatever asks for it.
            DB::afterRollBack(fn () => $this->outsideTransactions($send, $state));
        }
    }

    /**
     * The body of an event, exactly as it is sent and signed: the envelope
     * of docs/API.md section 5.1.
     *
     * @param  array<string, mixed>  $data
     */
    public static function envelope(string $eventId, string $type, int $teamId, array $data, bool $test = false, ?CarbonImmutable $at = null, bool $livemode = true): string
    {
        return (string) json_encode([
            'id' => $eventId,
            'type' => $type,
            'created_at' => ($at ?? CarbonImmutable::now())->utc()->format('Y-m-d\TH:i:s\Z'),
            'workspace_id' => $teamId,
            // False for an event about something made with a test API key, and for a test endpoint's test event.
            'livemode' => $livemode,
            'test' => $test,
            'data' => $data === [] ? (object) [] : $data,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * A new event ID. Made once per event and the same for every endpoint,
     * retry and resend: receivers deduplicate on it.
     */
    public static function newEventId(): string
    {
        return 'evt_'.Str::lower((string) Str::ulid());
    }

    /**
     * @param  (Closure(): array<string, mixed>)|array<string, mixed>  $data
     * @param  (Closure(): list<string>)|list<string>  $channelIds
     */
    private function fanOut(int $teamId, WebhookEventType $type, Closure|array $data, Closure|array $channelIds, bool $livemode): ?string
    {
        $endpoints = WebhookEndpoint::query()
            ->where('team_id', $teamId)
            ->where('status', WebhookEndpointStatus::Enabled->value)
            ->where('livemode', $livemode)
            ->get()
            ->filter(fn (WebhookEndpoint $endpoint) => $endpoint->subscribesTo($type))
            ->values();

        if ($endpoints->isEmpty()) {
            return null;
        }

        // Only looked up when an endpoint filters by channel.
        if ($endpoints->contains(fn (WebhookEndpoint $endpoint) => $endpoint->channel_ids !== null)) {
            $channelIds = $channelIds instanceof Closure ? $channelIds() : $channelIds;

            $endpoints = $endpoints->filter(fn (WebhookEndpoint $endpoint) => $endpoint->wantsChannels($channelIds))->values();

            if ($endpoints->isEmpty()) {
                return null;
            }
        }

        // Webhooks come with API access. A workspace that lost it keeps its endpoints, and they stay quiet.
        $team = Team::query()->find($teamId);

        if ($team === null || ! $this->entitlements->for($team)->allows(Feature::Api)) {
            return null;
        }

        $data = $data instanceof Closure ? $data() : $data;

        // What the event is about is gone (a post deleted in the meantime): nothing to say.
        if ($data === []) {
            return null;
        }

        $eventId = self::newEventId();
        $body = self::envelope($eventId, $type->value, $teamId, $data, livemode: $livemode);

        foreach ($endpoints as $endpoint) {
            $delivery = WebhookDelivery::query()->create([
                'team_id' => $teamId,
                'webhook_endpoint_id' => $endpoint->id,
                'event_id' => $eventId,
                'event_type' => $type->value,
                'payload' => $body,
                'trigger' => WebhookDelivery::TRIGGER_EVENT,
                'next_attempt_at' => now(),
            ]);

            DeliverWebhookJob::dispatch($delivery->id)->afterCommit();
        }

        return $eventId;
    }
}
