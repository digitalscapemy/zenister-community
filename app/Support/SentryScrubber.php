<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use PDOException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\EventHint;
use Throwable;

/**
 * What leaves for Sentry is cleaned here first (config/sentry.php,
 * `before_send`, `before_send_transaction` and `before_breadcrumb`).
 *
 * Request bodies are never sent (`max_request_body_size`), and neither are
 * cookies, headers or the user's IP (`send_default_pii` is off). What is
 * left can still carry a secret or a person in passing: a Graph API address
 * with an `access_token` in its query, a bearer token quoted in an error, an
 * email address in a log line, the row a database error choked on. Those
 * are replaced in exception messages, the request address, extra data,
 * contexts, tags and every breadcrumb, at every level.
 */
final class SentryScrubber
{
    private const FILTERED = '[Filtered]';

    /** Query parameters and `key=value` pairs whose value is a secret. */
    private const SECRET_NAMES = 'access_token|refresh_token|id_token|token|client_secret|secret|api_key|apikey|key|password|passwd|code|signature|sig|hub\.verify_token|verify_token|oauth_verifier|appsecret_proof|fb_exchange_token|input_token';

    /** Array keys whose value is dropped whole, at any depth. */
    private const DROPPED_KEYS = self::SECRET_NAMES.'|authorization|cookie|email|phone|bindings';

    private const DATABASE_ERRORS = [QueryException::class, UniqueConstraintViolationException::class, PDOException::class];

    public static function event(Event $event, ?EventHint $hint = null): Event
    {
        foreach ($event->getExceptions() as $exception) {
            // A database error quotes the row it choked on (the bindings, and in
            // Postgres a DETAIL line with the values): keep the statement with `?`.
            $exception->setValue(in_array($exception->getType(), self::DATABASE_ERRORS, true)
                ? self::queryMessage($hint?->exception, $exception->getValue())
                : self::text($exception->getValue()));
        }

        $message = $event->getMessage();

        if ($message !== null) {
            $event->setMessage(self::text($message), $event->getMessageParams(), $event->getMessageFormatted() === null ? null : self::text($event->getMessageFormatted()));
        }

        $request = $event->getRequest();
        unset($request['data'], $request['cookies'], $request['headers'], $request['env']);
        $event->setRequest(self::clean($request));

        $event->setExtra(self::clean($event->getExtra()));
        $event->setTags(array_map(fn (string $tag): string => self::text($tag), $event->getTags()));

        foreach ($event->getContexts() as $name => $context) {
            $event->setContext((string) $name, self::clean($context));
        }

        $event->setBreadcrumb(array_map(self::breadcrumb(...), $event->getBreadcrumbs()));

        // A transaction's spans (when tracing is on): SQL, HTTP calls with their query.
        foreach ($event->getSpans() as $span) {
            $description = $span->getDescription();

            if ($description !== null) {
                $span->setDescription(self::text($description));
            }

            // setData() only merges, so a key that cleaning renamed (an email) would
            // stay under its old name: the span's data is replaced whole instead.
            $clean = self::clean((array) $span->getData());
            (fn () => $this->data = $clean)->call($span);
        }

        return $event;
    }

    public static function breadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        if ($message !== null) {
            $breadcrumb = $breadcrumb->withMessage(self::text($message));
        }

        $metadata = $breadcrumb->getMetadata();

        foreach (array_keys($metadata) as $key) {
            $breadcrumb = $breadcrumb->withoutMetadata((string) $key);
        }

        foreach (self::clean($metadata) as $key => $value) {
            $breadcrumb = $breadcrumb->withMetadata((string) $key, $value);
        }

        return $breadcrumb;
    }

    /**
     * A secret found in free text is replaced (`access_token=abc`,
     * `"client_secret":"abc"`, `Bearer abc`), and so is an email address.
     */
    public static function text(string $text): string
    {
        $names = self::SECRET_NAMES;

        $text = (string) preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $text);
        $text = (string) preg_replace("/(?<=[?&;\\s\"'(]|^)({$names})=([^&\\s\"'#)]+)/i", '$1='.self::FILTERED, $text);
        $text = (string) preg_replace("/(\"(?:{$names})\"\\s*:\\s*\")([^\"]*)(\")/i", '$1'.self::FILTERED.'$3', $text);

        return (string) preg_replace('/\b(Bearer|Basic|OAuth)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 '.self::FILTERED, $text);
    }

    /**
     * Every level of an array: a key named like a secret (or an email, a
     * phone, SQL bindings) loses its value whole, other text is cleaned,
     * and keys are cleaned too (a log context keyed by an email address).
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function clean(array $data, int $depth = 0): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $name = is_string($key) ? self::text($key) : $key;

            $out[$name] = match (true) {
                is_string($key) && preg_match('/^(?:'.self::DROPPED_KEYS.')$/i', $key) === 1 => self::FILTERED,
                is_string($value) => self::text($value),
                is_array($value) => $depth >= 8 ? self::FILTERED : self::clean($value, $depth + 1),
                is_object($value) => self::FILTERED,
                default => $value,
            };
        }

        return $out;
    }

    private static function queryMessage(?Throwable $exception, string $fallback): string
    {
        if ($exception instanceof QueryException) {
            $state = $exception->errorInfo[0] ?? null;
            $code = is_string($state) ? $state : (string) $exception->getCode();

            return "SQLSTATE[{$code}] on: {$exception->getSql()}";
        }

        // No statement to show: the code alone.
        return preg_match('/SQLSTATE\[[0-9A-Z]+\]/', $fallback, $match) === 1 ? $match[0] : 'Database error';
    }
}
