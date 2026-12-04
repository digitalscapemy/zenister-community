<?php

namespace App\Filament\Resources\BlogPosts;

use App\Audit\Audit;
use App\Blog\BlogImages;
use App\Filament\Resources\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Filament\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Filament\Support\AuthorizesAsSuperadmin;
use App\Models\BlogPost;
use App\Support\Cloud;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * Posts of the public blog at /blog. A post stays a draft until it has a
 * publish date; a date in the future schedules it.
 */
class BlogPostResource extends Resource
{
    use AuthorizesAsSuperadmin;

    // The public blog pages come with the cloud edition.
    protected static function inEdition(): bool
    {
        return Cloud::installed();
    }

    protected static ?string $model = BlogPost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Blog posts';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Post')
                    ->columnSpan(2)
                    ->components([
                        TextInput::make('title')
                            ->required()
                            ->maxLength(200)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $state, ?BlogPost $record): void {
                                // A new post takes its address from the title until one is typed.
                                if ($record === null && blank($get('slug'))) {
                                    $set('slug', BlogPost::slugFrom((string) $state));
                                }
                            }),
                        TextInput::make('slug')
                            ->label('Address')
                            ->prefix(fn (): string => rtrim(url('/blog'), '/').'/')
                            ->maxLength(200)
                            ->regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
                            ->helperText('Lower case letters, numbers and dashes. Left empty, it is made from the title. If another post has it, -2 is added.'),
                        Textarea::make('excerpt')
                            ->rows(2)
                            ->maxLength(500)
                            ->helperText('One or two sentences for the blog list and for sharing.'),
                        MarkdownEditor::make('body')
                            ->required()
                            ->minHeight('28rem')
                            ->fileAttachmentsDisk(BlogImages::disk())
                            ->fileAttachmentsDirectory(BlogImages::DIRECTORY)
                            ->fileAttachmentsAcceptedFileTypes(array_keys(BlogImages::TYPES))
                            ->fileAttachmentsMaxSize(BlogImages::MAX_BYTES / 1024)
                            ->saveUploadedFileAttachmentUsing(fn (TemporaryUploadedFile $file): string => BlogImages::store((string) $file->get()))
                            ->getFileAttachmentUrlUsing(fn (mixed $file): ?string => is_string($file) && BlogImages::isBlogPath($file) ? BlogImages::url($file) : null)
                            ->helperText('Markdown. Drop images into the editor to add them. HTML is not allowed and is removed.'),
                    ]),
                Section::make('Publishing')
                    ->columnSpan(1)
                    ->components([
                        DateTimePicker::make('published_at')
                            ->label('Publish at')
                            ->seconds(false)
                            ->helperText('Empty: a draft nobody sees. A date in the future: published then.'),
                        FileUpload::make('cover_image')
                            ->label('Cover image')
                            ->image()
                            ->disk(BlogImages::disk())
                            ->directory(BlogImages::DIRECTORY)
                            ->visibility('private')
                            ->acceptedFileTypes(array_keys(BlogImages::TYPES))
                            ->maxSize(BlogImages::MAX_BYTES / 1024)
                            ->saveUploadedFileUsing(function (TemporaryUploadedFile $file): string {
                                try {
                                    return BlogImages::store((string) $file->get());
                                } catch (InvalidArgumentException $e) {
                                    throw ValidationException::withMessages(['cover_image' => $e->getMessage()]);
                                }
                            })
                            ->getUploadedFileUsing(fn (string $file): ?array => BlogImages::isBlogPath($file)
                                ? ['name' => basename($file), 'size' => 0, 'type' => null, 'url' => BlogImages::url($file)]
                                : null)
                            ->deleteUploadedFileUsing(fn (string $file) => BlogImages::delete($file))
                            ->helperText('Shown on the blog and when the post is shared. 1200 x 630 works best.'),
                        TextInput::make('cover_alt')
                            ->label('Cover description')
                            ->maxLength(255)
                            ->helperText('What the picture shows, for screen readers and search.'),
                        TagsInput::make('tags')
                            ->placeholder('Add a tag')
                            ->helperText('Up to 10. Readers can filter the blog by tag.'),
                    ]),
                Section::make('Search engines')
                    ->columnSpan(2)
                    ->collapsible()
                    ->components([
                        TextInput::make('seo_title')
                            ->label('Title for search')
                            ->maxLength(120)
                            ->helperText('Left empty, the post title is used. Keep it under about 60 characters.'),
                        Textarea::make('seo_description')
                            ->label('Description for search')
                            ->rows(2)
                            ->maxLength(320)
                            ->helperText('Left empty, the excerpt is used. 120 to 160 characters works best.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->searchable()
                    ->sortable()
                    ->limit(70)
                    ->description(fn (BlogPost $record): string => '/blog/'.$record->slug),
                TextColumn::make('status')
                    ->state(fn (BlogPost $record): string => $record->status())
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        BlogPost::STATUS_PUBLISHED => 'success',
                        BlogPost::STATUS_SCHEDULED => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('published_at')
                    ->label('Publish date')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('Not set'),
                TextColumn::make('author.name')
                    ->label('Author')
                    ->placeholder('Unknown')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Changed')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        BlogPost::STATUS_DRAFT => 'Draft',
                        BlogPost::STATUS_SCHEDULED => 'Scheduled',
                        BlogPost::STATUS_PUBLISHED => 'Published',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        BlogPost::STATUS_DRAFT => $query->whereNull('published_at'),
                        BlogPost::STATUS_SCHEDULED => $query->where('published_at', '>', now()),
                        BlogPost::STATUS_PUBLISHED => $query->where('published_at', '<=', now()),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('View')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (BlogPost $record): string => $record->url(), shouldOpenInNewTab: true)
                    ->visible(fn (BlogPost $record): bool => $record->isLive()),
                EditAction::make(),
                DeleteAction::make()
                    ->after(function (BlogPost $record): void {
                        BlogImages::delete($record->cover_image);
                        Audit::admin('admin.blog.deleted', $record, ['slug' => $record->slug], summary: $record->title);
                    }),
            ]);
    }

    protected static function abilities(?Model $record): array
    {
        return ['viewAny', 'view', 'create', 'update', 'delete'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogPosts::route('/'),
            'create' => CreateBlogPost::route('/create'),
            'edit' => EditBlogPost::route('/{record}/edit'),
        ];
    }

    /**
     * A post as the audit log records it. The body is left out: it is long,
     * and the post itself keeps it.
     *
     * @return array<string, mixed>
     */
    public static function auditSnapshot(BlogPost $post): array
    {
        return [
            'title' => $post->title,
            'slug' => $post->slug,
            'status' => $post->status(),
            'published_at' => $post->published_at?->toIso8601String(),
            'tags' => $post->tags,
            'cover_image' => $post->cover_image,
            'body_length' => mb_strlen($post->body),
        ];
    }
}
