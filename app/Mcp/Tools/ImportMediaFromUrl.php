<?php

namespace App\Mcp\Tools;

use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Mcp\Support\MediaImporter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class ImportMediaFromUrl extends ZenisterTool
{
    protected string $name = 'import_media_from_url';

    protected string $title = 'Import media from a URL';

    protected string $description = 'Copy an image, video, GIF or PDF from a public https address into the media library and get its media_id. The address must be the file itself and reachable without signing in. This is the only way to add a file here: a file on the user\'s computer has to be uploaded by the user in Zenister (Media), after which list_media finds it. Never send file bytes or base64.';

    protected string $scope = Scopes::MEDIA_WRITE;

    public function schema(JsonSchema $schema): array
    {
        return [
            'source_url' => $schema->string()->description('The file\'s public https address.')->required(),
            'filename' => $schema->string()->description('A name for the file in the library. Default: the last part of the address.'),
            'alt_text' => $schema->string()->description('A description of the image for people who cannot see it.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'source_url' => ['required', 'string', 'max:2000'],
            'filename' => ['sometimes', 'nullable', 'string', 'max:255'],
            'alt_text' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $context->requirePermission(TeamPermission::UploadMedia, 'add files to the media library');

        $media = app(MediaImporter::class)->import(
            $context->team,
            $context->user,
            $input['source_url'],
            $input['filename'] ?? null,
            $input['alt_text'] ?? null,
        );

        return $this->ok(match ($media->status) {
            MediaStatus::Ready => "Imported {$media->original_name}. Use its id in media_ids.",
            MediaStatus::Failed => 'The file was downloaded but cannot be used: see `error`.',
            default => "Imported {$media->original_name}; it is still being processed. Call get_media until it is ready.",
        }, Compact::media($media));
    }
}
