<?php

namespace App\Mcp\Tools;

use App\Api\UploadLinks\UploadLinks;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Posts\ScheduleTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class CreateMediaUploadLink extends ZenisterTool
{
    protected string $name = 'create_media_upload_link';

    protected string $title = 'Get a link to upload media';

    protected string $description = 'For a file on the user\'s computer, which you cannot read or send: a link to a small upload page where the user drops files that go into the workspace\'s media library. Give the user the `url` exactly as it is; it works without signing in, once, until it expires or they press Done, so it is for the user only. Then call get_media_upload_link with the `upload_link_id` to see which files arrived, and use a file\'s id in `media_ids` once its status is "ready". The files are added in the user\'s name and count against the plan\'s storage. For a file that is already at a public address use import_media_from_url instead.';

    protected string $scope = Scopes::MEDIA_WRITE;

    public function schema(JsonSchema $schema): array
    {
        $bounds = UploadLinks::bounds();

        return [
            'max_files' => $schema->integer()->description("How many files the link takes, 1 to {$bounds['max_files']}. Default {$bounds['default_files']}. Ask for what the post needs."),
            'expires_in_minutes' => $schema->integer()->description("How long the link works, {$bounds['min_minutes']} to {$bounds['max_minutes']}. Default {$bounds['default_minutes']}."),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $bounds = UploadLinks::bounds();

        $input = $request->validate([
            'max_files' => ['sometimes', 'nullable', 'integer', 'min:1', "max:{$bounds['max_files']}"],
            'expires_in_minutes' => ['sometimes', 'nullable', 'integer', "min:{$bounds['min_minutes']}", "max:{$bounds['max_minutes']}"],
        ]);

        $context->requirePermission(TeamPermission::UploadMedia, 'add files to the media library');

        $links = app(UploadLinks::class);

        [$link, $url] = $links->create(
            $context->team,
            $context->user,
            true,
            clientName: $context->clientName,
            maxFiles: isset($input['max_files']) ? (int) $input['max_files'] : null,
            minutes: isset($input['expires_in_minutes']) ? (int) $input['expires_in_minutes'] : null,
        );

        $expiresAt = $link->expires_at->toIso8601String();

        return $this->ok('Give the user this link. They drop their files on that page; then call get_media_upload_link.', [
            'upload_link_id' => $link->id,
            'url' => $url,
            'workspace' => $context->team->name,
            // Whoever has the link can add files until it is used up or expires: it is for the user only.
            'requires_sign_in' => false,
            'max_files' => $link->max_files,
            'max_total_bytes' => $link->max_total_bytes,
            'expires_at' => $expiresAt,
            'local_time' => Compact::local($expiresAt, ScheduleTime::zone($context->team)),
            'next' => 'get_media_upload_link',
        ]);
    }
}
