<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Problems\Problem;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * `GET /openapi.yaml`: the OpenAPI 3.1 description of this API, the file
 * `docs/openapi.yaml`. Public, like the docs: it holds no workspace data,
 * so it needs no key and counts against no limit.
 *
 * tests/Feature/Api/OpenApiTest.php fails when a route is missing from it.
 */
class OpenApiController extends Controller
{
    public const PATH = 'docs/openapi.yaml';

    public function __invoke(): Response
    {
        $path = base_path(self::PATH);

        if (! is_file($path)) {
            throw new Problem('route_not_found', Response::HTTP_NOT_FOUND, 'The OpenAPI document is not part of this build.');
        }

        return response((string) file_get_contents($path), Response::HTTP_OK, [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}
