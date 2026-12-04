<?php

namespace App\Filament\Resources\BlogPosts\Pages;

use App\Audit\Audit;
use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Models\BlogPost;
use Filament\Resources\Pages\CreateRecord;

class CreateBlogPost extends CreateRecord
{
    protected static string $resource = BlogPostResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['author_id'] = auth()->id();
        $data['slug'] = BlogPost::slugFrom(filled($data['slug'] ?? null) ? (string) $data['slug'] : (string) $data['title']);

        return $data;
    }

    protected function afterCreate(): void
    {
        $post = $this->getRecord();

        if ($post instanceof BlogPost) {
            Audit::admin('admin.blog.created', $post, BlogPostResource::auditSnapshot($post), summary: $post->title);
        }
    }
}
