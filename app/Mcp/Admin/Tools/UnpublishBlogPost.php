<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Mcp\Admin\AdminBlog;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[IsIdempotent]
class UnpublishBlogPost extends AdminTool
{
    protected string $name = 'unpublish_blog_post';

    protected string $title = 'Unpublish blog post';

    protected string $description = 'Take a post off the blog (or cancel its schedule): it becomes a draft again. Nothing is deleted.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post\'s id, or its slug.')->required(),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required']]);

        $post = AdminLookup::blogPost($input['post_id']);

        if ($post->published_at === null) {
            return $this->ok("\"{$post->title}\" is already a draft.", AdminBlog::present($post));
        }

        $post->forceFill(['published_at' => null])->save();

        Audit::admin('admin.blog.unpublished', $post, ['published_at' => null], summary: $post->title, by: $context->user);

        return $this->ok("\"{$post->title}\" is a draft again and off the blog.", AdminBlog::present($post->load('author')));
    }
}
