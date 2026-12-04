<?php

namespace App\Mcp\Tools;

use App\Api\UploadLinks\UploadLink;
use App\Api\UploadLinks\UploadLinks;
use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Mcp\Support\ToolError;
use App\Models\Media;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetMediaUploadLink extends ZenisterTool
{
    protected string $name = 'get_media_upload_link';

    protected string $title = 'See what was uploaded through a link';

    protected string $description = 'Where an upload link from create_media_upload_link stands, and the files that arrived through it. `status`: "pending" (the user can still add files), "completed" (they pressed Done, or the last file arrived) or "expired". Use a file\'s `id` in `media_ids` once its status is "ready"; call again, or get_media, while one is "processing". The link\'s address is not repeated here: it is only given when the link is made.';

    protected string $scope = Scopes::MEDIA_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'upload_link_id' => $schema->string()->description('`upload_link_id` from create_media_upload_link.')->required(),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate(['upload_link_id' => ['required', 'string']]);

        $context->requirePermission(TeamPermission::ViewPosts, 'see the media library');

        $links = app(UploadLinks::class);

        $link = $links->find($context->team, $input['upload_link_id'], true)
            ?? throw new ToolError('not_found', 'No upload link with that upload_link_id exists in this workspace.', 404);

        $files = $links->arrived($link);
        $ready = $files->filter(fn (Media $media) => $media->status === MediaStatus::Ready)->count();
        $processing = $files->filter(fn (Media $media) => $media->status === MediaStatus::Processing)->count();

        return $this->ok(match (true) {
            $files->isEmpty() && $link->status() === UploadLink::PENDING => 'No file has arrived yet. Wait for the user, then check again.',
            $files->isEmpty() => "The link is {$link->status()} and no file arrived through it.",
            $processing > 0 => "{$files->count()} file(s) arrived; {$processing} still being processed. Check again in a few seconds.",
            default => "{$files->count()} file(s) arrived, {$ready} ready to use.",
        }, self::link($link, array_values($files->map(fn (Media $media) => Compact::media($media))->all())));
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @return array<string, mixed>
     */
    private static function link(UploadLink $link, array $files): array
    {
        return [
            'upload_link_id' => $link->id,
            'status' => $link->status(),
            'max_files' => $link->max_files,
            'max_total_bytes' => $link->max_total_bytes,
            'files' => $files,
            'expires_at' => $link->expires_at->toIso8601String(),
            'completed_at' => $link->completed_at?->toIso8601String(),
        ];
    }
}
