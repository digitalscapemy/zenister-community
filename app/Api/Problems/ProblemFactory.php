<?php

namespace App\Api\Problems;

use App\Api\Posts\Preflight;
use App\Api\PublicId;
use App\Api\RequestId;
use App\Exceptions\EntitlementException;
use App\Exceptions\MediaProblem;
use App\Exceptions\Posts\ChannelNeedsReconnect;
use App\Exceptions\Posts\PostException;
use App\Exceptions\Posts\PostValidationFailed;
use App\Exceptions\Webhooks\InvalidWebhookState;
use App\Inbox\InboxProblem;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns anything that goes wrong in an API request into the one error
 * format of docs/API.md section 1.10: `application/problem+json` with a
 * stable `code` and the request's ID.
 */
final class ProblemFactory
{
    /** Rule names of Laravel's validator, as field codes of docs/API.md section 2.2. */
    private const RULE_CODES = [
        'Required' => 'required',
        'RequiredWith' => 'required',
        'RequiredIf' => 'required',
        'Present' => 'required',
        'Filled' => 'required',
        'String' => 'invalid_type',
        'Array' => 'invalid_type',
        'List' => 'invalid_type',
        'Integer' => 'invalid_type',
        'Numeric' => 'invalid_type',
        'Boolean' => 'invalid_type',
        'Uuid' => 'invalid_format',
        'Regex' => 'invalid_format',
        'Url' => 'invalid_format',
        'Timezone' => 'invalid_format',
        'Date' => 'invalid_timestamp',
        'DateFormat' => 'invalid_timestamp',
    ];

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function make(Request $request, string $code, int $status, string $detail, array $extra = [], array $headers = []): JsonResponse
    {
        $requestId = RequestId::for($request);

        return new JsonResponse([
            'type' => 'https://zenister.ai/problems/'.$code,
            'title' => ucfirst(str_replace('_', ' ', $code)),
            'status' => $status,
            'detail' => $detail,
            'instance' => 'urn:zenister:request:'.$requestId,
            'code' => $code,
            'request_id' => $requestId,
            ...$extra,
        ], $status, [...$headers, 'Content-Type' => 'application/problem+json', 'Request-Id' => $requestId]);
    }

    public static function fromThrowable(Throwable $e, Request $request): JsonResponse
    {
        return match (true) {
            $e instanceof Problem => $e->render($request),
            $e instanceof ValidationException => self::make($request, 'validation_failed', 422, self::countDetail($e), ['errors' => self::errors($e)]),
            $e instanceof AuthenticationException => self::make($request, 'missing_credentials', 401, 'Send an API key in the Authorization header.', [], ['WWW-Authenticate' => 'Bearer']),
            $e instanceof AuthorizationException, $e instanceof AccessDeniedHttpException => Problem::roleForbidden()->render($request),
            $e instanceof ModelNotFoundException => self::missingModel($e, $request),
            $e instanceof NotFoundHttpException => $e->getPrevious() instanceof ModelNotFoundException
                ? self::missingModel($e->getPrevious(), $request)
                : self::make($request, 'route_not_found', 404, 'This path does not exist in the API.'),
            $e instanceof MethodNotAllowedHttpException => self::make($request, 'method_not_allowed', 405, 'This method is not allowed for this path.', [
                'allowed_methods' => array_values(array_filter(array_map('trim', explode(',', (string) ($e->getHeaders()['Allow'] ?? ''))))),
            ], array_intersect_key(array_map(fn ($value) => (string) $value, $e->getHeaders()), ['Allow' => true])),
            $e instanceof EntitlementException => self::make($request, $e->code(), EntitlementException::STATUS, $e->getMessage(), [...$e->context(), 'upgrade_url' => $e->upgradeUrl()]),
            $e instanceof PostValidationFailed => self::make($request, 'preflight_failed', 422, $e->getMessage(), ['issues' => Preflight::issues($e->report)]),
            $e instanceof ChannelNeedsReconnect => self::make($request, 'channel_reconnect_required', 409, $e->getMessage(), [
                'channel_id' => PublicId::encode(PublicId::CHANNEL, $e->channelId),
                'reconnect_url' => null,
            ]),
            $e instanceof PostException => self::make($request, $e->errorCode(), $e->status(), $e->getMessage(), $e->errorCode() === 'invalid_state'
                ? ['current_status' => null, 'allowed_statuses' => []]
                : $e->context()),
            $e instanceof InboxProblem => self::inbox($e, $request),
            $e instanceof InvalidWebhookState => Problem::invalidState($e->getMessage())->render($request),
            $e instanceof MediaProblem => self::make($request, $e->problem, $e->status, $e->getMessage(), $e->context),
            $e instanceof ThrottleRequestsException => self::make($request, 'rate_limited', 429, 'Too many requests. Wait, then try again.', ['bucket' => 'standard'], array_map(fn ($value) => (string) $value, $e->getHeaders())),
            $e instanceof PostTooLargeException => self::make($request, 'payload_too_large', 413, 'The request body is too large.', ['max_bytes' => (int) config('api.max_body_bytes')]),
            $e instanceof HttpExceptionInterface => self::http($e, $request),
            default => self::make($request, 'internal_error', 500, 'Something went wrong on our side. The request can be tried again.'),
        };
    }

    /**
     * What the inbox refuses, under the codes of docs/API.md section 2.
     */
    private static function inbox(InboxProblem $e, Request $request): JsonResponse
    {
        return match ($e->problem) {
            'forbidden' => Problem::roleForbidden(detail: $e->getMessage())->render($request),
            'validation_failed' => Problem::invalid('text', 'invalid_value', $e->getMessage())->render($request),
            'unknown_reference' => Problem::invalid('assignee_member_id', 'unknown_reference', $e->getMessage())->render($request),
            'invalid_time' => Problem::invalid('snoozed_until', 'invalid_value', $e->getMessage())->render($request),
            'invalid_state' => Problem::invalidState($e->getMessage())->render($request),
            default => self::make($request, $e->problem, $e->status, $e->getMessage()),
        };
    }

    private static function http(HttpExceptionInterface $e, Request $request): JsonResponse
    {
        return match ($e->getStatusCode()) {
            Response::HTTP_UNAUTHORIZED => self::make($request, 'invalid_credentials', 401, 'This API key is not valid.'),
            Response::HTTP_FORBIDDEN => Problem::roleForbidden()->render($request),
            Response::HTTP_NOT_FOUND => self::make($request, 'resource_not_found', 404, 'Nothing with this ID exists in this workspace.', ['resource' => null, 'id' => null]),
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE => self::make($request, 'payload_too_large', 413, 'The request body is too large.', ['max_bytes' => (int) config('api.max_body_bytes')]),
            Response::HTTP_UNSUPPORTED_MEDIA_TYPE => self::make($request, 'unsupported_media_type', 415, 'Send the body as application/json.'),
            Response::HTTP_UNPROCESSABLE_ENTITY => self::make($request, 'validation_failed', 422, $e->getMessage() !== '' ? $e->getMessage() : 'The request is not valid.', ['errors' => []]),
            Response::HTTP_TOO_MANY_REQUESTS => self::make($request, 'rate_limited', 429, 'Too many requests. Wait, then try again.', ['bucket' => 'standard']),
            Response::HTTP_SERVICE_UNAVAILABLE => self::make($request, 'service_unavailable', 503, 'Zenister is not available right now. Try again shortly.'),
            default => $e->getStatusCode() >= 500
                ? self::make($request, 'internal_error', 500, 'Something went wrong on our side. The request can be tried again.')
                : self::make($request, 'invalid_request', $e->getStatusCode(), $e->getMessage() !== '' ? $e->getMessage() : 'The request cannot be carried out.'),
        };
    }

    /**
     * @param  ModelNotFoundException<*>  $e
     */
    private static function missingModel(ModelNotFoundException $e, Request $request): JsonResponse
    {
        $resource = Str::snake(class_basename($e->getModel()));

        return self::make($request, 'resource_not_found', 404, 'Nothing with this ID exists in this workspace.', ['resource' => $resource, 'id' => null]);
    }

    private static function countDetail(ValidationException $e): string
    {
        $count = count($e->errors());

        return $count === 1 ? '1 field is invalid.' : "{$count} fields are invalid.";
    }

    /**
     * Laravel's validation errors as `errors[]`: one entry per field, with
     * the field as a dotted path with indexes (`targets[0].channel_id`).
     *
     * @return list<array{field: string, code: string, message: string}>
     */
    private static function errors(ValidationException $e): array
    {
        $failed = $e->validator->failed();
        $data = $e->validator instanceof Validator ? $e->validator->getData() : [];
        $errors = [];

        foreach ($e->errors() as $field => $messages) {
            $rule = array_key_first($failed[$field] ?? []);
            $value = data_get($data, $field);

            $code = match (true) {
                // Thrown by an action with a message only: an ID that points at nothing, or a value it refuses.
                $rule === null => str_ends_with((string) $field, '_id') ? 'unknown_reference' : 'invalid_value',
                $rule === 'Max' => match (true) {
                    is_array($value) => 'too_many',
                    is_string($value) => 'too_long',
                    default => 'invalid_value',
                },
                $rule === 'Min' => is_string($value) || is_array($value) ? 'too_short' : 'invalid_value',
                default => self::RULE_CODES[$rule] ?? 'invalid_value',
            };

            $errors[] = Problem::field(self::path((string) $field), $code, (string) ($messages[0] ?? 'This value is not valid.'));
        }

        return $errors;
    }

    /**
     * `targets.0.channel_id` as `targets[0].channel_id`.
     */
    public static function path(string $field): string
    {
        return (string) preg_replace('/\.(\d+)(?=\.|$)/', '[$1]', $field);
    }
}
