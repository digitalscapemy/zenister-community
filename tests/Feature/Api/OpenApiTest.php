<?php

use App\Api\ApiScope;
use App\Api\OpenApi\OpenApiDocument;
use App\Http\Controllers\Api\V1\OpenApiController;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

/*
| docs/openapi.yaml describes the API that exists: every route under
| /api/v1 is in it, and nothing is in it that is not a route.
*/

/**
 * "GET /posts/{}" for every route under /api/v1, the fallback left out.
 * Parameter names differ between the routes (`{post}`) and the document
 * (`{post_id}`), so they are compared without their names.
 *
 * @return list<string>
 */
function apiRoutes(): array
{
    $operations = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var LaravelRoute $route */
        if (! str_starts_with($route->uri(), 'api/v1/') || $route->isFallback) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $operations[] = $method.' '.preg_replace('/\{[^}]+\}/', '{}', substr($route->uri(), strlen('api/v1')));
        }
    }

    sort($operations);

    return $operations;
}

/**
 * @return array<string, mixed>
 */
function openApi(): array
{
    return Yaml::parseFile(base_path(OpenApiController::PATH));
}

it('describes every route of the API, and only routes that exist', function () {
    $documented = [];

    foreach (openApi()['paths'] as $path => $operations) {
        foreach (array_keys($operations) as $method) {
            $documented[] = strtoupper($method).' '.preg_replace('/\{[^}]+\}/', '{}', $path);
        }
    }

    sort($documented);

    expect(array_values(array_diff(apiRoutes(), $documented)))->toBe([], 'Routes missing from docs/openapi.yaml')
        ->and(array_values(array_diff($documented, apiRoutes())))->toBe([], 'Operations in docs/openapi.yaml that are not routes')
        ->and(count($documented))->toBeGreaterThan(60);
});

it('is a well-formed OpenAPI 3.1 document whose references resolve', function () {
    $document = openApi();

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['components']['securitySchemes']['apiKey']['scheme'])->toBe('bearer');

    $operationIds = [];
    $scopes = array_map(fn (ApiScope $scope) => $scope->value, ApiScope::available());

    foreach ($document['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            $operationIds[] = $operation['operationId'];

            expect($operation['responses'])->not->toBeEmpty("{$method} {$path} has no responses");

            // Every path parameter is declared.
            preg_match_all('/\{([^}]+)\}/', $path, $matches);
            $declared = array_column(array_filter($operation['parameters'] ?? [], fn (array $parameter) => ($parameter['in'] ?? null) === 'path'), 'name');

            expect($declared)->toEqualCanonicalizing($matches[1], "{$method} {$path} path parameters");

            // Every operation but the document itself names a scope a key can have.
            if ($path !== '/openapi.yaml') {
                expect($scopes)->toContain($operation['x-required-scope']);
            }
        }
    }

    expect($operationIds)->toBe(array_values(array_unique($operationIds)));

    // Every $ref points at something that is there.
    $references = [];
    array_walk_recursive($document, function ($value, $key) use (&$references) {
        if ($key === '$ref') {
            $references[] = $value;
        }
    });

    foreach (array_unique($references) as $reference) {
        expect(data_get($document, str_replace('/', '.', ltrim($reference, '#/'))))->not->toBeNull("{$reference} does not resolve");
    }
});

it('is exactly what `api:openapi` generates from the routes and the fragments', function () {
    $this->artisan('api:openapi', ['--check' => true])->assertSuccessful();

    // What the routes say is in the document without anybody writing it down.
    $paths = openApi()['paths'];

    expect($paths['/threads/bulk']['post']['x-required-scope'])->toBe('inbox:write')
        ->and($paths['/threads/bulk']['post']['description'])->toContain('Needs the Inbox in the plan')->toContain('live_key_required')
        ->and($paths['/threads/bulk']['post']['responses'])->toHaveKeys(['401', '402', '403', '429'])
        ->and($paths['/batches']['post']['description'])->toContain('`batch_create` bucket ('.config('api.rate_limits.batch_create').' a minute)')
        ->and($paths['/batches/{batch_id}/rows']['get']['description'])->toContain('`heavy` bucket')
        ->and(array_column($paths['/invites/{invite_id}']['delete']['parameters'], 'name'))->toBe(['invite_id'])
        ->and($paths['/media/upload_links']['post'])->not->toHaveKey('x-live-key-required')
        ->and($paths['/connect_links']['post']['x-live-key-required'])->toBeTrue();
});

it('refuses to generate a document that would not match the routes', function () {
    Route::get('api/v1/undocumented/{thing}', fn () => null);

    [, $problems] = app(OpenApiDocument::class)->generate();

    expect($problems)->toBe(['GET /undocumented/{} is a route without a fragment under app/Api/OpenApi/paths.']);

    $this->artisan('api:openapi', ['--check' => true])->assertFailed()->expectsOutputToContain('GET /undocumented/{} is a route without a fragment');
});

it('serves the document without a key', function () {
    $response = $this->get('/api/v1/openapi.yaml')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('application/yaml')
        ->and($response->headers->get('Request-Id'))->toStartWith('req_')
        ->and(Yaml::parse($response->getContent())['info']['title'])->toBe('Zenister API');
});
