<?php

namespace App\Flows\Steps;

use App\Flows\TriggerContext;
use App\Support\SafeHttp;
use App\Support\UnsafeUrlException;
use App\Webhooks\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;

/**
 * "Call a webhook": one signed POST with what set the flow off.
 *
 * - Through SafeHttp: https only, never a private address, the connection
 *   pinned to the addresses that were checked, no redirects followed.
 * - Signed like the Developer webhooks (App\Webhooks\WebhookSignature),
 *   with the flow's own `whsec_` secret. `webhook-id` is the run and the
 *   action, so a receiver can ignore a request it already handled.
 * - Any 2xx within 10 seconds is a success. Anything else is tried again a
 *   few times by the runner, then the action fails.
 */
class SendWebhookStep implements Step
{
    public const USER_AGENT = 'Zenister-Flows/1';

    public const EVENT = 'flow.action';

    public const TIMEOUT = 10;

    public function notBefore(array $config, TriggerContext $context): ?CarbonImmutable
    {
        return null;
    }

    public function run(StepInput $input): array
    {
        $url = (string) ($input->config['url'] ?? '');
        $id = "{$input->run->id}.{$input->index}";
        $now = CarbonImmutable::now();

        $body = (string) json_encode([
            'id' => $id,
            'type' => self::EVENT,
            'created_at' => $now->toIso8601String(),
            'data' => [
                'flow' => ['id' => $input->flow->id, 'name' => $input->flow->name],
                'run_id' => $input->run->id,
                'trigger' => [
                    'type' => $input->context->type->value,
                    'summary' => $input->context->summary,
                ],
                'variables' => $input->context->variables,
                'refs' => array_filter($input->context->refs, fn ($value) => $value !== null),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $secret = $input->flow->signing_secret;

        if ($secret === null || $secret === '') {
            throw new StepFailed('no_secret', 'This flow has no signing secret. Save the flow again to make one.');
        }

        try {
            $response = SafeHttp::pending($url)
                ->timeout(self::TIMEOUT)
                ->withUserAgent(self::USER_AGENT)
                ->withHeaders(WebhookSignature::headers([$secret], $id, $now->getTimestamp(), $body))
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (UnsafeUrlException $e) {
            throw new StepFailed('blocked_address', $e->getMessage());
        } catch (ConnectionException) {
            throw new StepFailed('connection_failed', 'The address could not be reached.', retryable: true);
        }

        if (! $response->successful()) {
            throw new StepFailed(
                'webhook_refused',
                "The address answered {$response->status()}.",
                ['response_status' => $response->status()],
                $response->serverError() || $response->status() === 429,
            );
        }

        return ['response_status' => $response->status(), 'webhook_id' => $id];
    }
}
