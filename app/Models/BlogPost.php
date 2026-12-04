<?php

namespace App\Models;

use App\Blog\BlogImages;
use App\Blog\BlogMarkdown;
use Database\Factories\BlogPostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * A post on the public blog (/blog). Draft while `published_at` is null,
 * scheduled while it is in the future, live from that moment on.
 *
 * @property int $id
 * @property string $title
 * @property string $slug
 * @property string|null $excerpt
 * @property string $body
 * @property string|null $cover_image
 * @property string|null $cover_alt
 * @property list<string>|null $tags
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property int|null $author_id
 * @property Carbon|null $published_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $author
 */
#[Fillable([
    'title', 'slug', 'excerpt', 'body', 'cover_image', 'cover_alt', 'tags',
    'seo_title', 'seo_description', 'author_id', 'published_at',
])]
class BlogPost extends Model
{
    /** @use HasFactory<BlogPostFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHED = 'published';

    protected static function boot(): void
    {
        parent::boot();

        static::saving(function (BlogPost $post) {
            $post->slug = $post->uniqueSlug(self::slugFrom(filled($post->slug) ? $post->slug : $post->title));
            $post->tags = $post->tags === null ? null : self::cleanTags($post->tags);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * Posts anybody may read: published, and not in the future.
     *
     * @param  Builder<BlogPost>  $query
     * @return Builder<BlogPost>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    public function isLive(): bool
    {
        return $this->published_at !== null && $this->published_at->lte(now());
    }

    public function status(): string
    {
        return match (true) {
            $this->published_at === null => self::STATUS_DRAFT,
            $this->published_at->isFuture() => self::STATUS_SCHEDULED,
            default => self::STATUS_PUBLISHED,
        };
    }

    public function url(): string
    {
        // The public blog pages come with the cloud edition (App\Support\Cloud).
        return Route::has('blog.show') ? route('blog.show', $this->slug) : url('blog/'.$this->slug);
    }

    public function coverUrl(): ?string
    {
        return $this->cover_image === null || $this->cover_image === '' ? null : BlogImages::url($this->cover_image);
    }

    /** The body as safe HTML. */
    public function html(): string
    {
        return BlogMarkdown::toHtml($this->body);
    }

    /** About 220 words a minute, at least one. */
    public function readingMinutes(): int
    {
        return max(1, (int) ceil(str_word_count(strip_tags(BlogMarkdown::toHtml($this->body))) / 220));
    }

    /** The excerpt, or the first words of the body when there is none. */
    public function summary(): string
    {
        if ($this->excerpt !== null && trim($this->excerpt) !== '') {
            return trim($this->excerpt);
        }

        $text = trim((string) preg_replace('/\s+/', ' ', strip_tags(BlogMarkdown::toHtml($this->body))));

        return Str::limit($text, 200);
    }

    /** The slug, or the slug with -2, -3, ... when another post has it. */
    public function uniqueSlug(string $slug): string
    {
        $taken = fn (string $candidate): bool => self::query()
            ->where('slug', $candidate)
            ->when($this->exists, fn (Builder $query) => $query->whereKeyNot($this->getKey()))
            ->exists();

        $candidate = $slug;

        for ($n = 2; $taken($candidate); $n++) {
            $candidate = Str::limit($slug, 190, '').'-'.$n;
        }

        return $candidate;
    }

    public static function slugFrom(string $text): string
    {
        $slug = Str::slug(Str::limit($text, 180, ''));

        return $slug !== '' ? $slug : 'post-'.Str::lower(Str::random(6));
    }

    /**
     * Lower case, trimmed, no duplicates, at most 10.
     *
     * @param  array<array-key, mixed>  $tags
     * @return list<string>
     */
    public static function cleanTags(array $tags): array
    {
        $clean = [];

        foreach ($tags as $tag) {
            if (! is_string($tag)) {
                continue;
            }

            $tag = Str::limit(trim(Str::lower($tag)), 40, '');

            if ($tag !== '' && ! in_array($tag, $clean, true)) {
                $clean[] = $tag;
            }
        }

        return array_slice($clean, 0, 10);
    }
}
