<?php

namespace App\Http\Controllers\Webhooks;

use App\Enums\EmailSuppressionReason;
use App\Http\Controllers\Controller;
use App\Models\EmailSuppression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Receives Sendscape events. Hard bounces and spam complaints add the address to the suppression list.
 *
 * The signature is checked by the VerifySendscapeSignature middleware before this runs.
 */
class SendscapeWebhookController extends Controller
{
    /**
     * How long a handled event id is remembered. Sendscape retries for about 26 hours.
     */
    private const DEDUPE_DAYS = 7;

    public function __invoke(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) json_decode($request->getContent(), true);

        $eventId = $payload['id'] ?? $request->header('Sendscape-Event-Id');
        $type = $payload['type'] ?? $request->header('Sendscape-Event');

        if (! is_string($eventId) || $eventId === '' || ! is_string($type)) {
            return response()->json(['status' => 'ignored']);
        }

        $dedupeKey = 'sendscape:webhook:'.$eventId;

        if (! Cache::add($dedupeKey, true, now()->addDays(self::DEDUPE_DAYS))) {
            return response()->json(['status' => 'duplicate']);
        }

        try {
            $suppressed = $this->handle($type, $eventId, (array) ($payload['data'] ?? []));
        } catch (Throwable $e) {
            // Let Sendscape's retry process the event again.
            Cache::forget($dedupeKey);

            throw $e;
        }

        return response()->json(['status' => $suppressed > 0 ? 'processed' : 'ignored']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return int number of addresses handled
     */
    private function handle(string $type, string $eventId, array $data): int
    {
        [$reason, $recipients] = match ($type) {
            'email.bounced' => [EmailSuppressionReason::HardBounce, $this->hardBounceRecipients($data)],
            'email.complained' => [EmailSuppressionReason::Complaint, $this->complaintRecipients($data)],
            default => [null, []],
        };

        if ($reason === null) {
            return 0;
        }

        foreach ($recipients as $recipient) {
            EmailSuppression::suppress($recipient, $reason, EmailSuppression::SOURCE_SENDSCAPE, [
                'event_id' => $eventId,
                'event_type' => $type,
                'email_id' => $data['id'] ?? null,
                'message_id' => $data['message_id'] ?? null,
                'bounce' => $data['bounce'] ?? null,
                'complaint' => $data['complaint'] ?? null,
            ]);
        }

        Log::info('Sendscape webhook suppressed recipients.', [
            'event_id' => $eventId,
            'type' => $type,
            'count' => count($recipients),
        ]);

        return count($recipients);
    }

    /**
     * Only permanent bounces suppress; a "Transient" bounce (full mailbox, etc.) does not.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function hardBounceRecipients(array $data): array
    {
        $bounceType = Arr::get($data, 'bounce.type') ?? Arr::get($data, 'bounce_type');

        if (! is_string($bounceType) || strtolower($bounceType) !== 'permanent') {
            return [];
        }

        return $this->recipients(Arr::get($data, 'bounce.recipient'), $data);
    }

    /**
     * UNVERIFIED payload shape: the Sendscape docs list `complaint.recipient` but show no
     * example for email.complained. Falls back to `data.to` when the field is absent.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function complaintRecipients(array $data): array
    {
        return $this->recipients(Arr::get($data, 'complaint.recipient'), $data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function recipients(mixed $recipient, array $data): array
    {
        $candidates = is_string($recipient) && $recipient !== '' ? [$recipient] : Arr::wrap($data['to'] ?? []);

        return array_values(array_filter(
            $candidates,
            fn (mixed $email): bool => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        ));
    }
}
