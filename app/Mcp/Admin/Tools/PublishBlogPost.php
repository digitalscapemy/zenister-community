<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Mcp\Admin\AdminBlog;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\BlogPost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[IsOpenWorld]
class PublishBlogPost extends AdminTool
{
    protected string $name = 'publish_blog_post';

    protected string $title = 'Publish blog post';

    protected string $description = 'Put a post on the public blog now, or schedule it with publish_at. Anybody can read it from that moment. Only do this when the user asked for the post to go live.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post\'s id, or its slug.')->required(),
            'publish_at' => $schema->string()->description('When it goes live, ISO 8601 with an offset. Leave out for now.'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'post_id' => ['required'],
            'publish_at' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $post = AdminLookup::blogPost($input['post_id']);

        $post->forceFill(['published_at' => AdminBlog::publishAt($input['publish_at'] ?? null)])->save();

        Audit::admin('admin.blog.published', $post, ['published_at' => $post->published_at?->toIso8601String()], summary: $post->title, by: $context->user);

        return $this->ok($post->status() === BlogPost::STATUS_SCHEDULED
            ? "Scheduled: goes live at {$post->published_at?->toIso8601String()}."
            : "Published: {$post->url()}", AdminBlog::present($post->load('author')));
    }
}
