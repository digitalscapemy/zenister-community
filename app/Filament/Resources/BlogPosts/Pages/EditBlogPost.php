<?php

namespace App\Filament\Resources\BlogPosts\Pages;

use App\Audit\Audit;
use App\Blog\BlogImages;
use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Models\BlogPost;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditBlogPost extends EditRecord
{
    protected static string $resource = BlogPostResource::class;

    /** @var array<string, mixed> */
    private array $auditBefore = [];

    protected function getHeaderActions(): array
    {
        return [
            Action::make('view')
                ->label('View on site')
                ->color('gray')
                ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                ->url(fn (BlogPost $record): string => $record->url(), shouldOpenInNewTab: true)
                ->visible(fn (BlogPost $record): bool => $record->isLive()),
            Action::make('publishNow')
                ->label('Publish now')
                ->icon(Heroicon::OutlinedRocketLaunch)
                ->requiresConfirmation()
                ->modalDescription('The post goes live on the blog at once.')
                ->visible(fn (BlogPost $record): bool => ! $record->isLive())
                ->action(fn (BlogPost $record) => $this->setPublishedAt($record, now(), 'admin.blog.published')),
            Action::make('unpublish')
                ->label('Unpublish')
                ->color('gray')
                ->icon(Heroicon::OutlinedEyeSlash)
                ->requiresConfirmation()
                ->modalDescription('The post becomes a draft again and leaves the blog.')
                ->visible(fn (BlogPost $record): bool => $record->published_at !== null)
                ->action(fn (BlogPost $record) => $this->setPublishedAt($record, null, 'admin.blog.unpublished')),
            DeleteAction::make()
                ->after(function (BlogPost $record): void {
                    BlogImages::delete($record->cover_image);
                    Audit::admin('admin.blog.deleted', $record, ['slug' => $record->slug], summary: $record->title);
                }),
        ];
    }

    protected function beforeSave(): void
    {
        $post = $this->getRecord();

        $this->auditBefore = $post instanceof BlogPost ? BlogPostResource::auditSnapshot($post) : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['slug'] = BlogPost::slugFrom(filled($data['slug'] ?? null) ? (string) $data['slug'] : (string) $data['title']);

        return $data;
    }

    protected function afterSave(): void
    {
        $post = $this->getRecord();

        if (! $post instanceof BlogPost) {
            return;
        }

        // A cover that was replaced or removed is not needed any more.
        $oldCover = $this->auditBefore['cover_image'] ?? null;

        if (is_string($oldCover) && $oldCover !== $post->cover_image) {
            BlogImages::delete($oldCover);
        }

        $changes = Audit::diff($this->auditBefore, BlogPostResource::auditSnapshot($post));

        if ($changes !== []) {
            Audit::admin('admin.blog.updated', $post, $changes, summary: $post->title);
        }
    }

    private function setPublishedAt(BlogPost $post, mixed $at, string $action): void
    {
        $post->forceFill(['published_at' => $at])->save();

        Audit::admin($action, $post, ['published_at' => $post->published_at?->toIso8601String()], summary: $post->title);

        $this->refreshFormData(['published_at']);
    }
}
