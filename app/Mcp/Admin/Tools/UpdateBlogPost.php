<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Blog\BlogImages;
use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Mcp\Admin\AdminBlog;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Throwable;

class UpdateBlogPost extends AdminTool
{
    protected string $name = 'update_blog_post';

    protected string $title = 'Update blog post';

    protected string $description = 'Change a blog post. Only the fields sent change; `body` replaces the whole body. A new cover replaces the old one; remove_cover takes it away. Does not publish or unpublish: use publish_blog_post and unpublish_blog_post. Changing the slug of a published post breaks links to its old address.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post\'s id, or its slug.')->required(),
            ...AdminBlog::schema($schema, creating: false),
            'remove_cover' => $schema->boolean()->description('true removes the cover image.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'post_id' => ['required'],
            ...AdminBlog::rules(creating: false),
            'remove_cover' => ['sometimes', 'nullable', 'boolean'],
        ]);

        $post = AdminLookup::blogPost($input['post_id']);
        $fields = AdminBlog::fields($input);
        $removeCover = (bool) ($input['remove_cover'] ?? false);

        if ($removeCover && (filled($input['cover_image_url'] ?? null) || filled($input['cover_image_base64'] ?? null))) {
            throw new ToolError('validation_failed', 'Send a new cover or remove_cover, not both.', 422);
        }

        $cover = AdminBlog::cover($input);

        if ($fields === [] && $cover === null && ! $removeCover) {
            throw new ToolError('validation_failed', 'Nothing to change: send at least one field.', 422);
        }

        $before = BlogPostResource::auditSnapshot($post);
        $oldCover = $post->cover_image;

        try {
            $post->fill($fields);

            if ($cover !== null || $removeCover) {
                $post->cover_image = $cover;
            }

            $post->save();
        } catch (Throwable $e) {
            BlogImages::delete($cover);

            throw $e;
        }

        // A cover that was replaced or removed is not needed any more.
        if ($oldCover !== null && $oldCover !== $post->cover_image) {
            BlogImages::delete($oldCover);
        }

        $changes = Audit::diff($before, BlogPostResource::auditSnapshot($post));

        if ($changes !== []) {
            Audit::admin('admin.blog.updated', $post, $changes, summary: $post->title, by: $context->user);
        }

        return $this->ok("Saved \"{$post->title}\" ({$post->status()}).", AdminBlog::present($post->load('author'), full: true));
    }
}
