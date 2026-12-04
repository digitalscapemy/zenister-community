<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail through the Sendscape HTTP API (POST {base_url}/emails).
 *
 * Contract source: https://sendscape.ai/docs (send-email, attachments,
 * custom-headers, tags, http-api).
 */
class SendscapeTransport extends AbstractTransport
{
    /**
     * Headers the API builds itself and refuses in `headers` (422 invalid_header).
     *
     * @var list<string>
     */
    private const RESERVED_HEADERS = [
        'from', 'sender', 'return-path', 'to', 'cc', 'bcc', 'reply-to', 'subject',
        'mime-version', 'content-type', 'content-transfer-encoding', 'content-disposition', 'content-id',
        'date', 'message-id', 'dkim-signature', 'received', 'authentication-results',
        'list-unsubscribe-post',
    ];

    /**
     * Tag name used for Laravel's single-value `->tag()`, since Sendscape tags are name/value pairs.
     */
    private const DEFAULT_TAG_NAME = 'category';

    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $apiKey,
        private readonly string $baseUrl = 'https://api.sendscape.ai/v1',
        private readonly int $timeout = 15,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();

        if (! $original instanceof Message) {
            throw new TransportException('Sendscape can only send structured messages, not raw MIME strings.');
        }

        $email = MessageConverter::toEmail($original);

        try {
            $response = $this->http
                ->withToken($this->apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                ->post(rtrim($this->baseUrl, '/').'/emails', $this->payload($email));
        } catch (ConnectionException $e) {
            throw new TransportException('Could not reach Sendscape: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            throw new TransportException($this->errorMessage($response), $response->status());
        }

        $emailId = $response->json('id');
        $messageId = $response->json('message_id');

        if (is_scalar($emailId)) {
            $original->getHeaders()->addTextHeader('X-Sendscape-Email-ID', (string) $emailId);
        }

        if (is_string($messageId) && $messageId !== '') {
            $message->setMessageId($messageId);
        }
    }

    /**
     * Build the JSON body for POST /emails.
     *
     * @return array<string, mixed>
     */
    private function payload(Email $email): array
    {
        $from = $email->getFrom()[0] ?? null;

        if (! $from instanceof Address) {
            throw new TransportException('Sendscape requires a from address.');
        }

        $payload = [
            'from' => $from->getName() === '' ? $from->getAddress() : $from->toString(),
            'to' => $this->addresses($email->getTo()),
            'subject' => (string) $email->getSubject(),
        ];

        foreach (['cc' => $email->getCc(), 'bcc' => $email->getBcc(), 'reply_to' => $email->getReplyTo()] as $field => $list) {
            if ($list !== []) {
                $payload[$field] = $this->addresses($list);
            }
        }

        $html = $email->getHtmlBody();
        $text = $email->getTextBody();

        if (is_string($html) && $html !== '') {
            $payload['html'] = $html;
        }

        if (is_string($text) && $text !== '') {
            $payload['text'] = $text;
        }

        if (($headers = $this->customHeaders($email)) !== []) {
            $payload['headers'] = $headers;
        }

        if (($tags = $this->tags($email)) !== []) {
            $payload['tags'] = $tags;
        }

        if (($attachments = $this->attachments($email)) !== []) {
            $payload['attachments'] = $attachments;
        }

        return $payload;
    }

    /**
     * Bare addresses only: the docs confirm display names for `from`, not for recipients.
     *
     * @param  array<int, Address>  $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return array_values(array_map(fn (Address $address): string => $address->getAddress(), $addresses));
    }

    /**
     * @return array<string, string>
     */
    private function customHeaders(Email $email): array
    {
        $headers = [];

        foreach ($email->getHeaders()->all() as $header) {
            if ($header instanceof TagHeader || $header instanceof MetadataHeader) {
                continue;
            }

            if (in_array(strtolower($header->getName()), self::RESERVED_HEADERS, true)) {
                continue;
            }

            $value = $header->getBodyAsString();

            if ($value !== '') {
                $headers[$header->getName()] = $value;
            }
        }

        return $headers;
    }

    /**
     * Laravel `->tag('x')` becomes {name: category, value: x}; `->metadata(k, v)` becomes {name: k, value: v}.
     * Names are unique per email on Sendscape, so later values replace earlier ones.
     *
     * @return list<array{name: string, value: string}>
     */
    private function tags(Email $email): array
    {
        $tags = [];

        foreach ($email->getHeaders()->all() as $header) {
            if ($header instanceof TagHeader) {
                $tags[self::DEFAULT_TAG_NAME] = $this->tagSafe($header->getValue());
            } elseif ($header instanceof MetadataHeader) {
                $tags[$this->tagSafe($header->getKey())] = $this->tagSafe($header->getValue());
            }
        }

        $list = [];

        foreach ($tags as $name => $value) {
            $list[] = ['name' => (string) $name, 'value' => $value];
        }

        return $list;
    }

    /**
     * Sendscape tags accept letters, digits, hyphens and underscores only (max 256).
     */
    private function tagSafe(string $value): string
    {
        return Str::limit((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $value), 256, '');
    }

    /**
     * @return list<array<string, string>>
     */
    private function attachments(Email $email): array
    {
        $attachments = [];

        foreach ($email->getAttachments() as $part) {
            $attachment = [
                'filename' => $part->getFilename() ?? 'attachment',
                'content' => base64_encode($part->getBody()),
                'content_type' => $part->getMediaType().'/'.$part->getMediaSubtype(),
            ];

            if ($part->getDisposition() === 'inline') {
                // Laravel's embed() references the generated content id; plain Symfony usage references the part name.
                $name = $part->getName();
                $contentId = $part->hasContentId() ? $part->getContentId() : $name;

                if ($name !== null && str_contains((string) $email->getHtmlBody(), 'cid:'.$name)) {
                    $contentId = $name;
                }

                if ($contentId !== null) {
                    $attachment['content_id'] = $contentId;
                }
            }

            $attachments[] = $attachment;
        }

        return $attachments;
    }

    /**
     * Errors are JSON: {"error": "<code>", "message": "..."}; validation failures add an `errors` object.
     */
    private function errorMessage(Response $response): string
    {
        $message = $response->json('message');
        $code = $response->json('error');
        $errors = $response->json('errors');

        $text = is_string($message) && $message !== ''
            ? $message
            : 'Sendscape request failed with HTTP '.$response->status().'.';

        if (is_string($code) && $code !== '') {
            $text .= ' ['.$code.']';
        }

        if (is_array($errors) && $errors !== []) {
            $text .= ' '.json_encode($errors);
        }

        return $text;
    }

    public function __toString(): string
    {
        return 'sendscape';
    }
}
