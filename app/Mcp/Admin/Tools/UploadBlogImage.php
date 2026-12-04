<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Blog\BlogImages;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;

class UploadBlogImage extends AdminTool
{
    protected string $name = 'upload_blog_image';

    protected string $title = 'Upload blog image';

    protected string $description = 'Store a picture for the blog, from a public https address or as base64, and get its public URL. Put it in a post\'s Markdown as ![what it shows](url). JPEG, PNG, WebP, GIF or AVIF, up to 8 MB. For a cover, pass the image to create_blog_post or update_blog_post instead.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->description('A public https image address. It is downloaded and stored.'),
            'base64' => $schema->string()->description('Or the image as base64, with or without a data: prefix.'),
            'alt' => $schema->string()->description('What the picture shows, for the Markdown returned.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'base64' => ['sometimes', 'nullable', 'string', 'max:12000000'],
            'alt' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $url = $input['url'] ?? null;
        $base64 = $input['base64'] ?? null;

        if (filled($url) === filled($base64)) {
            throw new ToolError('validation_failed', 'Send either url or base64.', 422);
        }

        $path = filled($url) ? BlogImages::fromUrl((string) $url) : BlogImages::fromBase64((string) $base64);
        $public = BlogImages::url($path);
        $alt = str_replace(['[', ']'], '', trim((string) ($input['alt'] ?? '')));

        Audit::admin('admin.mcp.blog_image_uploaded', ['blog_image', $path], ['source' => filled($url) ? 'url' : 'base64'], by: $context->user);

        return $this->ok("Stored. Use it as ![{$alt}]({$public})", [
            'url' => $public,
            'markdown' => "![{$alt}]({$public})",
        ]);
    }
}
