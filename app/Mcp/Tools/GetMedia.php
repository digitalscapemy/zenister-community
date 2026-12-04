<?php

namespace App\Mcp\Tools;

use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Mcp\Support\ToolError;
use App\Models\Media;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetMedia extends ZenisterTool
{
    protected string $name = 'get_media';

    protected string $title = 'Get media';

    protected string $description = 'One file in the media library: whether it is ready, still processing or failed (with the reason), and its type, size and dimensions. Call it again while the status is "processing".';

    protected string $scope = Scopes::MEDIA_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'media_id' => $schema->string()->description('The file\'s ID.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['media_id' => ['required', 'string']]);

        $context->requirePermission(TeamPermission::ViewPosts, 'see the media library');

        $media = Str::isUuid($input['media_id'])
            ? Media::query()->forTeam($context->team)->find(strtolower($input['media_id']))
            : null;

        if (! $media instanceof Media) {
            throw new ToolError('not_found', 'No file with that media_id exists in this workspace.', 404);
        }

        return $this->ok(match ($media->status) {
            MediaStatus::Ready => "{$media->original_name} is ready to use.",
            MediaStatus::Processing => "{$media->original_name} is still being processed. Check again in a few seconds.",
            MediaStatus::Failed => "{$media->original_name} could not be used.",
            default => "{$media->original_name} has not finished uploading.",
        }, Compact::media($media));
    }
}
