<?php

namespace App\Mcp\Admin\Tools;

use App\Audit\Audit;
use App\Blog\BlogImages;
use App\Mcp\Admin\AdminLookup;
use App\Mcp\Admin\AdminMcpContext;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class DeleteBlogPost extends AdminTool
{
    protected string $name = 'delete_blog_post';

    protected string $title = 'Delete blog post';

    protected string $description = 'Delete a blog post and its cover image for good. This cannot be undone; unpublish_blog_post hides a post without deleting it. Ask the user first, then call with confirm: true.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The post\'s id, or its slug.')->required(),
            ...self::confirmSchema($schema, 'delete this post for good'),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate(['post_id' => ['required'], 'confirm' => ['sometimes']]);

        $post = AdminLookup::blogPost($input['post_id']);

        self::requireConfirm($request, "delete the post \"{$post->title}\"");

        $post->delete();
        BlogImages::delete($post->cover_image);

        Audit::admin('admin.blog.deleted', $post, ['slug' => $post->slug], summary: $post->title, by: $context->user);

        return $this->ok("Deleted \"{$post->title}\".", ['id' => $post->id, 'slug' => $post->slug, 'deleted' => true]);
    }
}
