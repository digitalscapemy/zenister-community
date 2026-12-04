<?php

namespace Tests\Feature\Mail;

use App\Mail\Transport\SendscapeTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Tests\TestCase;

class SendscapeTransportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config([
            'services.sendscape.key' => 'ss_test_key',
            'services.sendscape.base_url' => 'https://api.sendscape.test/v1',
        ]);
    }

    private function transport(): SendscapeTransport
    {
        return new SendscapeTransport($this->app->make(HttpFactory::class), 'ss_test_key', 'https://api.sendscape.test/v1');
    }

    private function fakeAccepted(): void
    {
        Http::fake([
            'api.sendscape.test/*' => Http::response(['id' => 42, 'message_id' => '0107-abc', 'status' => 'accepted'], 202),
        ]);
    }

    public function test_it_posts_the_message_to_the_emails_endpoint(): void
    {
        $this->fakeAccepted();

        $email = (new Email)
            ->from(new Address('hello@zenister.test', 'Zenister'))
            ->to(new Address('ali@example.com', 'Ali'), 'siti@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->replyTo('support@zenister.test')
            ->subject('Welcome')
            ->html('<p>Hello</p>')
            ->text('Hello');

        $sent = $this->transport()->send($email);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.sendscape.test/v1/emails'
                && $request->hasHeader('Authorization', 'Bearer ss_test_key')
                && $request->isJson()
                && $request['from'] === '"Zenister" <hello@zenister.test>'
                && $request['to'] === ['ali@example.com', 'siti@example.com']
                && $request['cc'] === ['cc@example.com']
                && $request['bcc'] === ['bcc@example.com']
                && $request['reply_to'] === ['support@zenister.test']
                && $request['subject'] === 'Welcome'
                && $request['html'] === '<p>Hello</p>'
                && $request['text'] === 'Hello'
                && ! isset($request['headers'])
                && ! isset($request['tags'])
                && ! isset($request['attachments']);
        });

        $this->assertNotNull($sent);
        $this->assertSame('0107-abc', $sent->getMessageId());
        $this->assertSame('42', $sent->getOriginalMessage()->getHeaders()->get('X-Sendscape-Email-ID')?->getBodyAsString());
    }

    public function test_it_sends_custom_headers_tags_and_attachments(): void
    {
        $this->fakeAccepted();

        // Same as Laravel's $message->embedData(): the HTML references the part's generated content id.
        $logo = (new DataPart('PNG-BYTES', 'logo.png', 'image/png'))->asInline();
        $logoId = $logo->getContentId();

        $email = (new Email)
            ->from('hello@zenister.test')
            ->to('ali@example.com')
            ->subject('Receipt')
            ->html('<img src="cid:'.$logoId.'">')
            ->attach('PDF-BYTES', 'invoice.pdf', 'application/pdf')
            ->addPart($logo)
            ->embed('GIF-BYTES', 'pixel.gif', 'image/gif');

        $email->getHeaders()->addTextHeader('X-Entity-Ref-ID', 'order-42');
        $email->getHeaders()->add(new TagHeader('password reset'));
        $email->getHeaders()->add(new MetadataHeader('user_id', 'u_4821'));

        $this->transport()->send($email);

        Http::assertSent(function (Request $request) use ($logoId): bool {
            $attachments = $request['attachments'];

            return $request['from'] === 'hello@zenister.test'
                && $request['headers'] === ['X-Entity-Ref-ID' => 'order-42']
                && $request['tags'] === [
                    ['name' => 'category', 'value' => 'password_reset'],
                    ['name' => 'user_id', 'value' => 'u_4821'],
                ]
                && count($attachments) === 3
                && $attachments[0]['filename'] === 'invoice.pdf'
                && $attachments[0]['content'] === base64_encode('PDF-BYTES')
                && $attachments[0]['content_type'] === 'application/pdf'
                && ! isset($attachments[0]['content_id'])
                && $attachments[1]['filename'] === 'logo.png'
                && $attachments[1]['content'] === base64_encode('PNG-BYTES')
                && $attachments[1]['content_type'] === 'image/png'
                && $attachments[1]['content_id'] === $logoId
                // Embedded without a reference in the HTML: falls back to the part name.
                && $attachments[2]['content_id'] === 'pixel.gif';
        });
    }

    public function test_an_api_error_becomes_a_transport_exception_with_the_api_message(): void
    {
        Http::fake([
            'api.sendscape.test/*' => Http::response([
                'error' => 'domain_not_verified',
                'message' => "The sending domain 'example.com' is not verified for this account.",
            ], 422),
        ]);

        try {
            $this->transport()->send((new Email)->from('a@example.com')->to('b@example.com')->subject('x')->text('y'));
            $this->fail('Expected a TransportException.');
        } catch (TransportException $e) {
            $this->assertStringContainsString("The sending domain 'example.com' is not verified", $e->getMessage());
            $this->assertStringContainsString('domain_not_verified', $e->getMessage());
            $this->assertSame(422, $e->getCode());
        }
    }

    public function test_a_validation_error_includes_the_field_errors(): void
    {
        Http::fake([
            'api.sendscape.test/*' => Http::response([
                'message' => 'The given data was invalid.',
                'errors' => ['subject' => ['The subject field is required.']],
            ], 422),
        ]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/The given data was invalid\..*subject field is required/');

        $this->transport()->send((new Email)->from('a@example.com')->to('b@example.com')->subject('x')->text('y'));
    }

    public function test_a_server_error_without_json_becomes_a_transport_exception(): void
    {
        Http::fake(['api.sendscape.test/*' => Http::response('Bad gateway', 502)]);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Sendscape request failed with HTTP 502.');

        $this->transport()->send((new Email)->from('a@example.com')->to('b@example.com')->subject('x')->text('y'));
    }

    public function test_a_connection_failure_becomes_a_transport_exception(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not reach Sendscape: timed out');

        $this->transport()->send((new Email)->from('a@example.com')->to('b@example.com')->subject('x')->text('y'));
    }

    public function test_the_sendscape_mailer_is_registered_and_uses_the_configured_credentials(): void
    {
        $this->fakeAccepted();

        Mail::mailer('sendscape')->raw('Plain body', function (Message $message): void {
            $message->to('ali@example.com')->subject('Via mailer');
        });

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.sendscape.test/v1/emails'
                && $request->hasHeader('Authorization', 'Bearer ss_test_key')
                && $request['to'] === ['ali@example.com']
                && $request['subject'] === 'Via mailer'
                && $request['text'] === 'Plain body'
                && str_contains($request['from'], (string) config('mail.from.address'));
        });
    }
}
