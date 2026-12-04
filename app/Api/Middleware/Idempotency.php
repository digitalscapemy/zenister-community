<?php

namespace App\Api\Middleware;

use App\Api\ApiContext;
use App\Api\Problems\Problem;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Idempotency-Key` on every POST (docs/API.md section 1.8).
 *
 *   - Scope: workspace + mode (live or test) + method + path. Remembered
 *     for 24 hours.
 *   - Same key, same body: the first response is played again, with
 *     `Idempotent-Replayed: true`.
 *   - Same key, another body: `409 idempotency_key_reused`.
 *   - The first request is still running: `409 idempotency_in_progress`.
 *   - Only a 2xx is remembered. An error lets go of the key, so the retry
 *     really runs.
 *   - The remembered answer is stored encrypted: it can hold a secret that
 *     is otherwise shown once.
 *
 * PATCH, PUT and DELETE are idempotent by themselves: the header is ignored.
 *
 * Runs after RequireScope (see routes/api.php): a response is only played
 * again to a key that could have made the request itself.
 */
class Idempotency
{
    private const TABLE = 'api_idempotency_keys';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get('Idempotency-Key');

        if ($request->method() !== 'POST' || $key === null) {
            return $next($request);
        }

        if ($key === '' || strlen($key) > 255) {
            throw Problem::invalid('Idempotency-Key', $key === '' ? 'required' : 'too_long', 'The Idempotency-Key header must be 1 to 255 characters.');
        }

        $context = ApiContext::from($request);

        $scope = [
            'team_id' => $context->team->id,
            'livemode' => $context->livemode(),
            'method' => 'POST',
            'path' => substr($request->path(), 0, 255),
            'key' => $key,
        ];

        $hash = hash('sha256', (string) $request->getContent());

        $existing = $this->claim($scope, $hash);

        if ($existing !== null) {
            return $this->answer($existing, $hash);
        }

        $response = $next($request);

        if ($response->isSuccessful()) {
            DB::table(self::TABLE)->where($scope)->update([
                'response_status' => $response->getStatusCode(),
                // Some answers hold a secret that is given once (a webhook's `secret`, an upload
                // link's address, signed upload addresses): never kept readable in the database.
                'response_body' => Crypt::encryptString((string) $response->getContent()),
                'locked_until' => null,
            ]);
        } else {
            DB::table(self::TABLE)->where($scope)->delete();
        }

        return $response;
    }

    /**
     * Take the key for this request. Null = it is ours; a row = somebody
     * used the key before and that row decides the answer.
     *
     * @param  array{team_id: int, livemode: bool, method: string, path: string, key: string}  $scope
     */
    private function claim(array $scope, string $hash): ?stdClass
    {
        $row = [
            ...$scope,
            'request_hash' => $hash,
            'locked_until' => now()->addSeconds((int) config('api.idempotency.lock_seconds')),
            'expires_at' => now()->addHours((int) config('api.idempotency.ttl_hours')),
            'created_at' => now(),
        ];

        // One statement decides who is first, so two requests cannot both win.
        if (DB::table(self::TABLE)->insertOrIgnore($row) === 1) {
            return null;
        }

        /** @var stdClass|null $existing */
        $existing = DB::table(self::TABLE)->where($scope)->first();

        if ($existing === null) {
            return DB::table(self::TABLE)->insertOrIgnore($row) === 1 ? null : $this->claim($scope, $hash);
        }

        $expired = now()->greaterThanOrEqualTo($existing->expires_at);
        // A request that never finished (the process died): its lock ran out.
        $abandoned = $existing->response_status === null && $existing->locked_until !== null && now()->greaterThanOrEqualTo($existing->locked_until);

        if ($expired || ($abandoned && $existing->request_hash === $hash)) {
            $taken = DB::table(self::TABLE)->where('id', $existing->id)->where('request_hash', $existing->request_hash)->delete();

            return $taken === 1 && DB::table(self::TABLE)->insertOrIgnore($row) === 1 ? null : $this->claim($scope, $hash);
        }

        return $existing;
    }

    private function answer(stdClass $existing, string $hash): Response
    {
        if ($existing->request_hash !== $hash) {
            throw new Problem('idempotency_key_reused', Response::HTTP_CONFLICT, 'This Idempotency-Key was already used with a different request body.');
        }

        if ($existing->response_status === null) {
            throw new Problem('idempotency_in_progress', Response::HTTP_CONFLICT, 'The first request with this Idempotency-Key is still running.', [], ['Retry-After' => '1']);
        }

        try {
            $body = Crypt::decryptString((string) $existing->response_body);
        } catch (DecryptException) {
            // Written before answers were encrypted (such rows run out within 24 hours), or under another key.
            $body = str_starts_with((string) $existing->response_body, '{') ? (string) $existing->response_body : '{}';
        }

        return response($body, (int) $existing->response_status, [
            'Content-Type' => 'application/json',
            'Idempotent-Replayed' => 'true',
        ]);
    }
}
