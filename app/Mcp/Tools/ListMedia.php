<?php

namespace App\Mcp\Tools;

use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Mcp\McpContext;
use App\Mcp\OAuth\Scopes;
use App\Mcp\Support\Compact;
use App\Models\Media;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListMedia extends ZenisterTool
{
    protected string $name = 'list_media';

    protected string $title = 'List media';

    protected string $description = 'Files in the workspace\'s media library, newest first. Use a file\'s `id` in `media_ids` when writing a post. Only files with status "ready" can be published.';

    protected string $scope = Scopes::MEDIA_READ;

    public function schema(JsonSchema $schema): array
    {
        return [
            'q' => $schema->string()->description('Part of the file name or alt text.'),
            'kind' => $schema->string()->enum(array_column(MediaKind::cases(), 'value'))->description('Only this kind of file.'),
            'limit' => $schema->integer()->description('How many to return, 1 to 50. Default 25.'),
            'cursor' => $schema->string()->description('`next_cursor` of the previous page.'),
        ];
    }

    protected function run(Request $request, McpContext $context): ResponseFactory
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'kind' => ['sometimes', 'nullable', Rule::enum(MediaKind::class)],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $context->requirePermission(TeamPermission::ViewPosts, 'see the media library');

        $search = trim((string) ($input['q'] ?? ''));

        $page = Media::query()
            ->forTeam($context->team)
            ->whereIn('status', [MediaStatus::Ready->value, MediaStatus::Processing->value])
            ->when(isset($input['kind']), fn ($query) => $query->where('kind', $input['kind']))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';

                $query->where(fn ($query) => $query
                    ->whereRaw("lower(original_name) like ? escape '\\'", [$like])
                    ->orWhereRaw("lower(coalesce(alt_text, '')) like ? escape '\\'", [$like]));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(perPage: (int) ($input['limit'] ?? 25), cursor: $input['cursor'] ?? null);

        $data = array_map(fn (Media $media) => Compact::media($media), $page->items());

        return $this->ok(count($data).' file(s)'.($page->hasMorePages() ? ', more with next_cursor.' : '.'), [
            'data' => $data,
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }
}
