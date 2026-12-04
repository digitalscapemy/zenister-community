<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Blog\BlogImages;
use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Mcp\Admin\AdminBlog;
use App\Mcp\Admin\AdminMcpContext;
use App\Mcp\Support\ToolError;
use App\Models\BlogPost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Throwable;

class CreateBlogPost extends AdminTool
{
    protected string $name = 'create_blog_post';

    protected string $title = 'Create blog post';

    protected string $description = 'Write a new post for the public blog. It is saved as a DRAFT (not on the blog) unless publish is true: only publish when the user asked for the post to go live. With publish true and publish_at in the future, it is scheduled. You are the author. Answers with the post and its address.';

    public function schema(JsonSchema $schema): array
    {
        return [
            ...AdminBlog::schema($schema, creating: true),
            'publish' => $schema->boolean()->description('Default false: a draft. true: live now, or at publish_at.'),
            'publish_at' => $schema->string()->description('With publish true: when it goes live, ISO 8601 with an offset. Leave out for now.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            ...AdminBlog::rules(creating: true),
            'publish' => ['sometimes', 'nullable', 'boolean'],
            'publish_at' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $publish = (bool) ($input['publish'] ?? false);

        if (! $publish && filled($input['publish_at'] ?? null)) {
            throw new ToolError('validation_failed', 'publish_at only applies with publish: true. Leave it out to save a draft.', 422);
        }

        $publishedAt = $publish ? AdminBlog::publishAt($input['publish_at'] ?? null) : null;
        $cover = AdminBlog::cover($input);

        try {
            $post = new BlogPost(AdminBlog::fields($input));
            $post->cover_image = $cover;
            $post->author_id = $context->user->id;
            $post->published_at = $publishedAt;
            $post->save();
        } catch (Throwable $e) {
            BlogImages::delete($cover);

            throw $e;
        }

        Audit::admin('admin.blog.created', $post, BlogPostResource::auditSnapshot($post), summary: $post->title, by: $context->user);

        $status = $post->status();

        return $this->ok(match ($status) {
            BlogPost::STATUS_DRAFT => "Draft saved: \"{$post->title}\". It is not on the blog until it is published.",
            BlogPost::STATUS_SCHEDULED => "Scheduled: \"{$post->title}\" goes live at {$post->published_at?->toIso8601String()}.",
            default => "Published: {$post->url()}",
        }, AdminBlog::present($post->load('author'), full: true));
    }
}
