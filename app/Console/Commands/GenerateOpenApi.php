<?php

namespace App\Console\Commands;

use App\Api\OpenApi\OpenApiDocument;
use App\Http\Controllers\Api\V1\OpenApiController;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('api:openapi {--check : Write nothing; fail when docs/openapi.yaml is not what would be generated}')]
#[Description('Regenerate docs/openapi.yaml from the routes under /api/v1 and the fragments in app/Api/OpenApi')]
class GenerateOpenApi extends Command
{
    /**
     * Run after adding or changing an endpoint of the public API: give the
     * route a fragment under app/Api/OpenApi/paths, then run this. A route
     * without a fragment, or a fragment without a route, stops it.
     *
     * `--check` is for CI: it fails when the file in the repository is not
     * the one the routes and fragments give.
     */
    public function handle(OpenApiDocument $document): int
    {
        [$yaml, $problems] = $document->generate();

        if ($problems !== []) {
            $this->error('docs/openapi.yaml cannot be generated:');

            foreach ($problems as $problem) {
                $this->line("  - {$problem}");
            }

            return self::FAILURE;
        }

        $path = base_path(OpenApiController::PATH);
        $current = is_file($path) ? (string) file_get_contents($path) : null;
        $same = $current !== null && str_replace("\r\n", "\n", $current) === $yaml;

        if ($this->option('check')) {
            if (! $same) {
                $this->error(OpenApiController::PATH.' is out of date. Run `php artisan api:openapi`.');

                return self::FAILURE;
            }

            $this->info(OpenApiController::PATH.' is up to date.');

            return self::SUCCESS;
        }

        if ($same) {
            $this->info(OpenApiController::PATH.' is already up to date.');

            return self::SUCCESS;
        }

        file_put_contents($path, $yaml);

        $this->info('Wrote '.OpenApiController::PATH.' ('.substr_count($yaml, 'operationId:').' operations).');

        return self::SUCCESS;
    }
}
