<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\ApiContext;
use App\Api\Problems\Problem;
use App\Api\PublicId;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Base of the public API's controllers (docs/API.md). Each endpoint reads
 * strictly (App\Api\Input), runs the same action as the app, and answers
 * with an object from App\Api\Resources. Who may call it is decided by the
 * route's scope (routes/api.php) and by the action.
 */
abstract class ApiController extends Controller
{
    protected function context(Request $request): ApiContext
    {
        return ApiContext::from($request);
    }

    /**
     * The record ID behind the public ID in the path. A value that is not
     * an ID of that kind is simply an object that does not exist.
     *
     * @throws Problem
     */
    protected function id(Request $request, string $parameter, string $prefix, string $resource): string
    {
        $value = $request->route($parameter);

        return PublicId::uuid($prefix, $value) ?? throw Problem::notFound($resource, $value);
    }

    /**
     * A list page in the one shape every list has (docs/API.md section 1.6).
     *
     * @param  list<array<string, mixed>>  $data
     */
    protected function page(array $data, ?string $nextCursor): JsonResponse
    {
        return response()->json(['data' => $data, 'next_cursor' => $nextCursor]);
    }
}
