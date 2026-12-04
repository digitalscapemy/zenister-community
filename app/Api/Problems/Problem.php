<?php

namespace App\Api\Problems;

use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An API request that is refused, with a code from the catalogue in
 * docs/API.md section 2. An expected outcome, not a bug: it is not
 * reported, and it renders as `application/problem+json`.
 *
 *     throw Problem::notFound('post', $id);
 *     throw Problem::validation([Problem::field('schedule.at', 'in_the_past', 'Must be in the future.')]);
 */
class Problem extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra  Fields the catalogue lists for this code.
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $problem,
        public readonly int $status,
        string $detail,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($detail);
    }

    /**
     * One entry of `errors[]`.
     *
     * @return array{field: string, code: string, message: string}
     */
    public static function field(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }

    /**
     * @param  list<array{field: string, code: string, message: string}>  $errors
     */
    public static function validation(array $errors): self
    {
        $count = count($errors);

        return new self('validation_failed', Response::HTTP_UNPROCESSABLE_ENTITY, $count === 1 ? '1 field is invalid.' : "{$count} fields are invalid.", ['errors' => $errors]);
    }

    public static function invalid(string $field, string $code, string $message): self
    {
        return self::validation([self::field($field, $code, $message)]);
    }

    public static function notFound(string $resource, mixed $id): self
    {
        return new self('resource_not_found', Response::HTTP_NOT_FOUND, "No {$resource} with this ID exists in this workspace.", [
            'resource' => $resource,
            'id' => is_scalar($id) ? (string) $id : null,
        ]);
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function invalidState(string $detail, ?string $current = null, array $allowed = []): self
    {
        return new self('invalid_state', Response::HTTP_CONFLICT, $detail, [
            'current_status' => $current,
            'allowed_statuses' => $allowed,
        ]);
    }

    public static function insufficientScope(string $scope): self
    {
        return new self('insufficient_scope', Response::HTTP_FORBIDDEN, "This key does not have the {$scope} scope.", ['required_scope' => $scope]);
    }

    /**
     * The member the key acts as may not do this. `required_role` is the
     * lowest role that may.
     */
    public static function roleForbidden(?TeamPermission $permission = null, ?string $detail = null): self
    {
        $required = null;

        foreach (array_reverse(TeamRole::cases()) as $role) {
            if ($permission !== null && $role->hasPermission($permission)) {
                $required = $role->value;

                break;
            }
        }

        return new self('role_forbidden', Response::HTTP_FORBIDDEN, $detail ?? 'The member who created this key is not allowed to do this.', ['required_role' => $required]);
    }

    /**
     * A test key (`zen_test_…`) asked for something that only exists for
     * real: channels, queues, the inbox, flows and webhooks have no test
     * copy, so a test key reads them and never changes them.
     */
    public static function liveKeyRequired(string $detail): self
    {
        return new self('live_key_required', Response::HTTP_FORBIDDEN, $detail);
    }

    /**
     * Expected outcome; keep it out of the logs.
     */
    public function report(): void
    {
        //
    }

    public function render(Request $request): JsonResponse
    {
        return ProblemFactory::make($request, $this->problem, $this->status, $this->getMessage(), $this->extra, $this->headers);
    }
}
