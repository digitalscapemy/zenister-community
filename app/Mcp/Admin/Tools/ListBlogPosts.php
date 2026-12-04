<?php

namespace App\Mcp\Admin\Tools;

use App\Mcp\Admin\AdminBlog;
use App\Mcp\Admin\AdminMcpContext;
use App\Models\BlogPost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListBlogPosts extends AdminTool
{
    protected string $name = 'list_blog_posts';

    protected string $title = 'List blog posts';

    protected string $description = 'Posts of the public blog (/blog), newest first, with status: draft (not on the blog), scheduled (goes live at published_at) or published. Search the title and body. The body is shortened; get_blog_post has all of it.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum([BlogPost::STATUS_DRAFT, BlogPost::STATUS_SCHEDULED, BlogPost::STATUS_PUBLISHED]),
            'q' => $schema->string()->description('Words in the title or the body.'),
            'tag' => $schema->string(),
            ...self::pageSchema($schema),
        ];
    }

    protected function run(Request $request, AdminMcpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'in:draft,scheduled,published'],
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:40'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $q = trim((string) ($input['q'] ?? ''));
        $tag = strtolower(trim((string) ($input['tag'] ?? '')));

        $query = BlogPost::query()
            ->with('author:id,name')
            ->when(($input['status'] ?? null) === BlogPost::STATUS_DRAFT, fn ($query) => $query->whereNull('published_at'))
            ->when(($input['status'] ?? null) === BlogPost::STATUS_SCHEDULED, fn ($query) => $query->where('published_at', '>', now()))
            ->when(($input['status'] ?? null) === BlogPost::STATUS_PUBLISHED, fn ($query) => $query->live())
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('title', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('body', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->when($tag !== '', fn ($query) => $query->where('tags', 'like', '%"'.addcslashes($tag, '%_\\"').'"%'))
            ->orderByRaw('published_at is null desc')
            ->latest('published_at')
            ->latest('id');

        $page = self::page($query, $request, fn (BlogPost $post): array => AdminBlog::present($post));

        return $this->ok(count($page['data']).' post(s)'.($page['has_more'] ? ', more on the next page.' : '.'), $page);
    }
}
