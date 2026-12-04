<?php

namespace App\Api\Middleware;

use App\Api\Problems\Problem;
use App\Api\Problems\ProblemFactory;
use App\Api\RequestId;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The outermost layer of every API route. It gives the request its ID,
 * refuses a body that is not JSON, and makes sure whatever goes wrong
 * further in leaves as `application/problem+json` (docs/API.md 1.10).
 */
class StartApiRequest
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = RequestId::for($request);

        // The API speaks JSON whatever the client says it accepts.
        $request->headers->set('Accept', 'application/json');

        $response = $this->refuseBody($request) ?? $next($request);

        // An exception was rendered somewhere inside: render it our way.
        $exception = $response instanceof HttpResponse || $response instanceof JsonResponse ? $response->exception : null;

        if ($exception instanceof Throwable && ! $exception instanceof Problem) {
            $response = ProblemFactory::fromThrowable($exception, $request);
        }

        $response->headers->set('Request-Id', $requestId);

        return $response;
    }

    /**
     * A body must be a JSON object of at most `api.max_body_bytes`.
     */
    private function refuseBody(Request $request): ?Response
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            return null;
        }

        $body = (string) $request->getContent();
        $max = (int) config('api.max_body_bytes');

        if (strlen($body) > $max) {
            return ProblemFactory::make($request, 'payload_too_large', 413, 'The request body is too large.', ['max_bytes' => $max]);
        }

        if (trim($body) === '') {
            return null;
        }

        if (! $request->isJson()) {
            return ProblemFactory::make($request, 'unsupported_media_type', 415, 'Send the body as application/json.');
        }

        $decoded = json_decode($body, true);

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return ProblemFactory::make($request, 'invalid_json', 400, 'The request body is not a JSON object.');
        }

        return null;
    }
}
