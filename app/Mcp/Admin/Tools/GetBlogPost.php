<?php

namespace App\Mcp\Admin\Tools;

use App\Mcp\Admin\AdminBlog;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetBlogPost extends AdminTool
{
    protected string $name = 'get_blog_post';

    protected string $title = 'Get blog post';

    protected string $description = 'One blog post with its whole Markdown body, SEO fields, cover and status. Give post_id or slug.';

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

        return $this->ok("\"{$post->title}\" ({$post->status()}).", AdminBlog::present($post, full: true));
    }
}
