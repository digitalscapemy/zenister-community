<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Webhooks\CreateWebhookEndpoint;
use App\Actions\Webhooks\DeleteWebhookEndpoint;
use App\Actions\Webhooks\RedeliverWebhook;
use App\Actions\Webhooks\RotateWebhookSecret;
use App\Actions\Webhooks\SendTestWebhook;
use App\Actions\Webhooks\UpdateWebhookEndpoint;
use App\Api\ApiContext;
use App\Api\ApiTime;
use App\Api\Input;
use App\Api\Pagination\CursorPaginator;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEndpointStatus;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Webhooks\WebhookPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhook endpoints and their delivery log (docs/API.md section 4.14).
 * Everything goes through App\Actions\Webhooks, the actions behind the
 * Webhooks settings page.
 *
 * Endpoints receive the workspace's real events: a test key reads them and
 * never changes them, and never makes Zenister call an address.
 */
class WebhookController extends ApiController
{
    /**
     * E61 · `GET /webhooks`. Sort: `-created_at` (fixed).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $statuses = Input::oneOf('status', $query['status'] ?? null, array_column(WebhookEndpointStatus::cases(), 'value'));

        $endpoints = WebhookEndpoint::query()
            ->where('team_id', $context->team->id)
            ->when($statuses !== [], fn ($endpoints) => $endpoints->whereIn('status', $statuses));

        [$rows, $next] = CursorPaginator::paginate(
            $endpoints,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "webhooks|{$context->team->id}|".implode(',', $statuses),
            fn (WebhookEndpoint $endpoint) => $endpoint->getRawOriginal('created_at'),
            fn (WebhookEndpoint $endpoint) => $endpoint->id,
        );

        return $this->page(array_values($rows->map(fn (WebhookEndpoint $endpoint) => self::endpoint($endpoint))->all()), $next);
    }

    /**
     * E62 · `POST /webhooks`. The answer carries `secret` (`whsec_…`),
     * this once and never again.
     */
    public function store(Request $request, CreateWebhookEndpoint $action): JsonResponse
    {
        $body = Input::body($request, ['url' => true, 'events' => true, 'description' => true, 'channel_ids' => true]);

        Validator::make($body, [
            'url' => ['required', 'string'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'channel_ids' => ['sometimes', 'nullable', 'array'],
            'channel_ids.*' => ['string'],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('add a webhook endpoint: endpoints receive real events');

        $endpoint = $action->handle($context->actor, $context->team, self::input($body));

        return response()->json([...self::endpoint($endpoint), 'secret' => $endpoint->secret], Response::HTTP_CREATED);
    }

    /**
     * `GET /webhooks/{webhook_id}`.
     */
    public function show(Request $request): JsonResponse
    {
        Input::query($request, []);

        return response()->json(self::endpoint($this->find($request, $this->context($request))));
    }

    /**
     * E63 · `PATCH /webhooks/{webhook_id}`. `status: "enabled"` also
     * brings back an endpoint Zenister switched off. `rotate_secret: true`
     * makes a new secret, answered once; the old one signs for 24 hours more.
     */
    public function update(Request $request, UpdateWebhookEndpoint $update, RotateWebhookSecret $rotate): JsonResponse
    {
        $body = Input::body($request, [
            'url' => true,
            'events' => true,
            'description' => true,
            'channel_ids' => true,
            'status' => true,
            'rotate_secret' => true,
        ]);

        Validator::make($body, [
            'url' => ['sometimes', 'string'],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'channel_ids' => ['sometimes', 'nullable', 'array'],
            'channel_ids.*' => ['string'],
            'status' => ['sometimes', 'string', 'in:enabled,paused'],
            'rotate_secret' => ['sometimes', 'boolean'],
        ])->validate();

        $context = $this->context($request);
        $context->requireLive('change a webhook endpoint: endpoints receive real events');

        $endpoint = $update->handle($context->actor, $this->find($request, $context), self::input($body));
        $endpoint->setRelation('team', $context->team);

        if (($body['rotate_secret'] ?? false) === true) {
            $endpoint = $rotate->handle($context->actor, $endpoint);

            return response()->json([...self::endpoint($endpoint), 'secret' => $endpoint->secret]);
        }

        return response()->json(self::endpoint($endpoint));
    }

    /**
     * E64 · `DELETE /webhooks/{webhook_id}`, with its delivery log.
     */
    public function destroy(Request $request, DeleteWebhookEndpoint $action): Response
    {
        $context = $this->context($request);
        $context->requireLive('delete a webhook endpoint');

        $action->handle($context->actor, $this->find($request, $context));

        return response()->noContent();
    }

    /**
     * E65 · `GET /webhooks/{webhook_id}/deliveries`: one row per event
     * sent to the endpoint, kept for 30 days. `from` and `to` filter on
     * `created_at`. Sort: `-created_at` (fixed).
     */
    public function deliveries(Request $request): JsonResponse
    {
        $query = Input::query($request, [
            'status' => ['sometimes', 'string'],
            'event_type' => ['sometimes', 'string', 'max:100'],
            'event_id' => ['sometimes', 'string', 'max:100'],
            'from' => ['sometimes', 'string'],
            'to' => ['sometimes', 'string'],
            'limit' => Input::limitRule(),
            'cursor' => Input::cursorRule(),
        ]);

        $context = $this->context($request);
        $endpoint = $this->find($request, $context);

        $statuses = Input::oneOf('status', $query['status'] ?? null, array_column(WebhookDeliveryStatus::cases(), 'value'));
        $types = Input::csv($query['event_type'] ?? null);
        $from = isset($query['from']) ? Input::timestamp('from', $query['from']) : null;
        $to = isset($query['to']) ? Input::timestamp('to', $query['to']) : null;

        $deliveries = WebhookDelivery::query()
            ->where('team_id', $context->team->id)
            ->where('webhook_endpoint_id', $endpoint->id)
            ->when($statuses !== [], fn ($deliveries) => $deliveries->whereIn('status', $statuses))
            ->when($types !== [], fn ($deliveries) => $deliveries->whereIn('event_type', $types))
            ->when(isset($query['event_id']), fn ($deliveries) => $deliveries->where('event_id', $query['event_id']))
            ->when($from !== null, fn ($deliveries) => $deliveries->where('created_at', '>=', $from))
            ->when($to !== null, fn ($deliveries) => $deliveries->where('created_at', '<', $to));

        [$rows, $next] = CursorPaginator::paginate(
            $deliveries,
            'created_at',
            'id',
            true,
            (int) ($query['limit'] ?? 25),
            $query['cursor'] ?? null,
            "deliveries|{$endpoint->id}|".json_encode([$statuses, $types, $query['event_id'] ?? null, $query['from'] ?? null, $query['to'] ?? null]),
            fn (WebhookDelivery $delivery) => $delivery->getRawOriginal('created_at'),
            fn (WebhookDelivery $delivery) => $delivery->id,
        );

        return $this->page(array_values($rows->map(fn (WebhookDelivery $delivery) => self::delivery($delivery))->all()), $next);
    }

    /**
     * E66 · `POST /webhooks/{webhook_id}/deliveries/{delivery_id}/redeliver`:
     * the same event again, byte for byte, as a new delivery.
     */
    public function redeliver(Request $request, RedeliverWebhook $action): JsonResponse
    {
        Input::body($request, []);

        $context = $this->context($request);
        $context->requireLive('send an event again');

        $endpoint = $this->find($request, $context);
        $id = $this->id($request, 'delivery', PublicId::DELIVERY, 'delivery');

        $delivery = WebhookDelivery::query()
            ->where('team_id', $context->team->id)
            ->where('webhook_endpoint_id', $endpoint->id)
            ->find($id) ?? throw Problem::notFound('delivery', $request->route('delivery'));

        $copy = $action->handle($context->actor, $delivery->setRelation('endpoint', $endpoint));

        return response()->json(self::delivery($copy->refresh()), Response::HTTP_CREATED);
    }

    /**
     * E67 · `POST /webhooks/{webhook_id}/test`: one sample event, sent in
     * this request and never retried. An endpoint that does not answer is
     * not an API error: read `status`.
     */
    public function test(Request $request, SendTestWebhook $action): JsonResponse
    {
        $body = Input::body($request, ['event_type' => true]);

        Validator::make($body, ['event_type' => ['sometimes', 'string', 'max:100']])->validate();

        $context = $this->context($request);
        $context->requireLive('send a test event: it would call a real address');

        $delivery = $action->handle($context->actor, $this->find($request, $context), $body['event_type'] ?? null);

        return response()->json(self::delivery($delivery));
    }

    /**
     * The request as the actions take it: only the keys that were sent,
     * channels as record IDs.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function input(array $body): array
    {
        $input = array_intersect_key($body, array_flip(['url', 'events', 'description', 'status']));

        if (array_key_exists('channel_ids', $body)) {
            $input['channel_ids'] = [];

            foreach (array_values((array) $body['channel_ids']) as $index => $id) {
                $input['channel_ids'][] = PublicId::uuid(PublicId::CHANNEL, $id)
                    ?? throw Problem::invalid("channel_ids[{$index}]", 'unknown_reference', 'Channel does not exist in this workspace.');
            }
        }

        return $input;
    }

    /**
     * The WebhookEndpoint object. Never the secret.
     *
     * @return array<string, mixed>
     */
    private static function endpoint(WebhookEndpoint $endpoint): array
    {
        $row = WebhookPresenter::endpoint($endpoint);

        return [
            ...$row,
            'id' => PublicId::encode(PublicId::WEBHOOK, $endpoint->id),
            'channel_ids' => $endpoint->channel_ids === null
                ? null
                : array_map(fn (string $id) => PublicId::encode(PublicId::CHANNEL, $id), $endpoint->channel_ids),
            'last_success_at' => ApiTime::format($endpoint->last_success_at),
            'last_failure_at' => ApiTime::format($endpoint->last_failure_at),
            'previous_secret_expires_at' => ApiTime::fromIso($row['previous_secret_expires_at']),
            'created_at' => ApiTime::format($endpoint->created_at),
            'updated_at' => ApiTime::format($endpoint->updated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function delivery(WebhookDelivery $delivery): array
    {
        $row = WebhookPresenter::delivery($delivery);

        return [
            ...$row,
            'id' => PublicId::encode(PublicId::DELIVERY, $delivery->id),
            'webhook_id' => PublicId::encode(PublicId::WEBHOOK, $delivery->webhook_endpoint_id),
            'next_attempt_at' => ApiTime::fromIso($row['next_attempt_at']),
            'last_attempt_at' => ApiTime::format($delivery->last_attempt_at),
            'created_at' => ApiTime::format($delivery->created_at),
        ];
    }

    private function find(Request $request, ApiContext $context): WebhookEndpoint
    {
        $id = $this->id($request, 'webhook', PublicId::WEBHOOK, 'webhook');

        $endpoint = WebhookEndpoint::query()->where('team_id', $context->team->id)->find($id)
            ?? throw Problem::notFound('webhook', $request->route('webhook'));

        return $endpoint->setRelation('team', $context->team);
    }
}
