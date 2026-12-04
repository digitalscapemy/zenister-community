<?php

namespace Tests\Feature\Webhooks;

use App\Enums\EmailSuppressionReason;
use App\Http\Middleware\VerifySendscapeSignature;
use App\Models\EmailSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SendscapeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.sendscape.webhook_secret' => self::SECRET]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $overrides  header overrides (Sendscape-Timestamp, Sendscape-Signature)
     * @return TestResponse<Response>
     */
    private function deliver(array $payload, array $overrides = [], string $secret = self::SECRET): TestResponse
    {
        $body = (string) json_encode($payload);
        $timestamp = $overrides['Sendscape-Timestamp'] ?? (string) time();
        $signature = $overrides['Sendscape-Signature'] ?? VerifySendscapeSignature::sign($body, $timestamp, $secret);

        return $this->call('POST', '/webhooks/sendscape', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_SENDSCAPE_EVENT' => (string) ($payload['type'] ?? ''),
            'HTTP_SENDSCAPE_EVENT_ID' => (string) ($payload['id'] ?? ''),
            'HTTP_SENDSCAPE_TIMESTAMP' => $timestamp,
            'HTTP_SENDSCAPE_SIGNATURE' => $signature,
        ], $body);
    }

    /**
     * Shape taken from the email.bounced example in the Sendscape webhook docs.
     *
     * @return array<string, mixed>
     */
    private function bounce(string $id = 'evt_bounce_1', string $type = 'Permanent', string $recipient = 'Gone@Example.com'): array
    {
        return [
            'type' => 'email.bounced',
            'id' => $id,
            'created_at' => '2026-09-07T02:15:09+00:00',
            'data' => [
                'id' => 42,
                'message_id' => '0107019064ab1234-56c78d90',
                'from' => 'hello@zenister.test',
                'to' => [$recipient],
                'subject' => 'Your receipt',
                'status' => 'bounced',
                'bounce_type' => $type,
                'bounce' => [
                    'type' => $type,
                    'sub_type' => 'General',
                    'diagnostic_code' => 'smtp; 550 5.1.1 user unknown',
                    'recipient' => $recipient,
                    'timestamp' => '2026-09-07T02:15:09.000Z',
                ],
            ],
        ];
    }

    public function test_a_validly_signed_hard_bounce_suppresses_the_address(): void
    {
        $this->deliver($this->bounce())->assertOk()->assertJson(['status' => 'processed']);

        $suppression = EmailSuppression::query()->sole();

        $this->assertSame('gone@example.com', $suppression->email);
        $this->assertSame(EmailSuppressionReason::HardBounce, $suppression->reason);
        $this->assertSame('sendscape', $suppression->source);
        $this->assertSame('evt_bounce_1', $suppression->detail['event_id'] ?? null);
        $this->assertSame('smtp; 550 5.1.1 user unknown', $suppression->detail['bounce']['diagnostic_code'] ?? null);
    }

    public function test_a_soft_bounce_does_not_suppress(): void
    {
        $this->deliver($this->bounce(type: 'Transient'))->assertOk()->assertJson(['status' => 'ignored']);

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_a_complaint_suppresses_the_address(): void
    {
        $this->deliver([
            'type' => 'email.complained',
            'id' => 'evt_complaint_1',
            'data' => [
                'id' => 43,
                'to' => ['other@example.com'],
                'complaint' => ['feedback_type' => 'abuse', 'recipient' => 'angry@example.com', 'timestamp' => '2026-09-07T02:15:09.000Z'],
            ],
        ])->assertOk();

        $suppression = EmailSuppression::query()->sole();

        $this->assertSame('angry@example.com', $suppression->email);
        $this->assertSame(EmailSuppressionReason::Complaint, $suppression->reason);
    }

    public function test_a_complaint_without_a_recipient_field_falls_back_to_the_to_list(): void
    {
        $this->deliver([
            'type' => 'email.complained',
            'id' => 'evt_complaint_2',
            'data' => ['id' => 44, 'to' => ['angry@example.com']],
        ])->assertOk();

        $this->assertSame('angry@example.com', EmailSuppression::query()->sole()->email);
    }

    public function test_other_events_are_acknowledged_and_ignored(): void
    {
        $this->deliver(['type' => 'email.delivered', 'id' => 'evt_delivered_1', 'data' => ['to' => ['ok@example.com']]])
            ->assertOk()
            ->assertJson(['status' => 'ignored']);

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_the_same_event_id_is_only_processed_once(): void
    {
        $this->deliver($this->bounce('evt_same'))->assertOk()->assertJson(['status' => 'processed']);

        // An admin removes the address; a redelivery of the same event must not add it back.
        EmailSuppression::query()->delete();

        $this->deliver($this->bounce('evt_same'))->assertOk()->assertJson(['status' => 'duplicate']);
        $this->assertSame(0, EmailSuppression::query()->count());

        $this->deliver($this->bounce('evt_other'))->assertOk()->assertJson(['status' => 'processed']);
        $this->assertSame(1, EmailSuppression::query()->count());
    }

    public function test_two_events_for_the_same_address_keep_one_row(): void
    {
        $this->deliver($this->bounce('evt_a'))->assertOk();
        $this->deliver($this->bounce('evt_b'))->assertOk();

        $this->assertSame(1, EmailSuppression::query()->count());
    }

    public function test_a_wrong_signature_is_rejected(): void
    {
        $this->deliver($this->bounce(), secret: 'some-other-secret')->assertUnauthorized();
        $this->deliver($this->bounce(), ['Sendscape-Signature' => 'v1=deadbeef'])->assertUnauthorized();
        $this->deliver($this->bounce(), ['Sendscape-Signature' => ''])->assertUnauthorized();

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_a_stale_timestamp_is_rejected_even_with_a_matching_signature(): void
    {
        $this->deliver($this->bounce(), ['Sendscape-Timestamp' => (string) (time() - 301)])->assertUnauthorized();
        $this->deliver($this->bounce(), ['Sendscape-Timestamp' => (string) (time() + 301)])->assertUnauthorized();

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_a_tampered_body_is_rejected(): void
    {
        $timestamp = (string) time();
        $signature = VerifySendscapeSignature::sign((string) json_encode($this->bounce()), $timestamp, self::SECRET);

        $this->deliver($this->bounce(recipient: 'victim@example.com'), [
            'Sendscape-Timestamp' => $timestamp,
            'Sendscape-Signature' => $signature,
        ])->assertUnauthorized();

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_the_endpoint_refuses_requests_when_no_secret_is_configured(): void
    {
        config(['services.sendscape.webhook_secret' => null]);

        $this->deliver($this->bounce(), secret: '')->assertStatus(503);

        $this->assertSame(0, EmailSuppression::query()->count());
    }

    public function test_the_endpoint_needs_no_csrf_token_or_session(): void
    {
        $route = app('router')->getRoutes()->getByName('webhooks.sendscape');

        $this->assertNotNull($route);
        $this->assertNotContains('web', $route->gatherMiddleware());
    }
}
