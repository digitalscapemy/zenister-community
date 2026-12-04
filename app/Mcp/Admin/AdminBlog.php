<?php

namespace App\Mcp\Admin;

use App\Blog\BlogImages;
use App\Mcp\Support\ToolError;
use App\Models\BlogPost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What the blog tools of the admin MCP server share: the fields a post is
 * written with, how a post is answered with, and storing a picture.
 */
final class AdminBlog
{
    /**
     * Validation rules for the writable fields. `$creating` makes title and body required.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'min:1', 'max:200'],
            'body' => [$required, 'string', 'min:1', 'max:200000'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:200'],
            'excerpt' => ['sometimes', 'nullable', 'string', 'max:500'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:40'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:320'],
            'cover_image_url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'cover_image_base64' => ['sometimes', 'nullable', 'string', 'max:12000000'],
            'cover_alt' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * The schema of the writable fields.
     *
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema, bool $creating): array
    {
        $title = $schema->string()->description('Up to 200 characters. It is the page heading: do not repeat it at the top of the body.');
        $body = $schema->string()->description('The post in Markdown (## subheadings, lists, links, ![alt](url) images from upload_blog_image). Raw HTML is not shown.');

        return [
            'title' => $creating ? $title->required() : $title,
            'body' => $creating ? $body->required() : $body,
            'slug' => $schema->string()->description('The address part, /blog/{slug}. Made from the title when left out; -2, -3 ... is added when taken. Changing it on a live post breaks old links.'),
            'excerpt' => $schema->string()->description('One or two sentences for the blog list and for sharing. Up to 500 characters.'),
            'tags' => $schema->array()->items($schema->string())->description('Up to 10, lower case.'),
            'seo_title' => $schema->string()->description('Title for search engines, main keyword first. Up to 120 characters; the title is used when left out.'),
            'seo_description' => $schema->string()->description('120 to 160 characters ideally, at most 320.'),
            'cover_image_url' => $schema->string()->description('A public https image to use as the cover. It is downloaded and stored.'),
            'cover_image_base64' => $schema->string()->description('Or the cover image as base64 (a data: prefix is fine). JPEG, PNG, WebP, GIF or AVIF, up to 8 MB.'),
            'cover_alt' => $schema->string()->description('What the cover shows, for screen readers.'),
        ];
    }

    /**
     * The post's fields from the validated input, without the cover.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function fields(array $input): array
    {
        $fields = [];

        foreach (['title', 'body', 'slug', 'excerpt', 'tags', 'seo_title', 'seo_description', 'cover_alt'] as $key) {
            if (array_key_exists($key, $input)) {
                $value = $input[$key];
                $fields[$key] = is_string($value) && $key !== 'body' ? (trim($value) === '' ? null : trim($value)) : $value;
            }
        }

        if (array_key_exists('slug', $fields) && $fields['slug'] !== null) {
            $fields['slug'] = BlogPost::slugFrom((string) $fields['slug']);
        }

        return $fields;
    }

    /**
     * Store the cover the input names, if any, and return its path.
     *
     * @param  array<string, mixed>  $input
     */
    public static function cover(array $input): ?string
    {
        $url = $input['cover_image_url'] ?? null;
        $base64 = $input['cover_image_base64'] ?? null;

        if (filled($url) && filled($base64)) {
            throw new ToolError('validation_failed', 'Send cover_image_url or cover_image_base64, not both.', 422);
        }

        if (filled($url)) {
            return BlogImages::fromUrl((string) $url);
        }

        if (filled($base64)) {
            return BlogImages::fromBase64((string) $base64);
        }

        return null;
    }

    /**
     * When a post should go live: now, or the moment asked for.
     */
    public static function publishAt(mixed $at): Carbon
    {
        if ($at === null || $at === '') {
            return Carbon::now();
        }

        try {
            return Carbon::parse((string) $at);
        } catch (\Throwable) {
            throw new ToolError('validation_failed', 'publish_at is not a date. Use ISO 8601, for example 2026-12-01T09:00:00+08:00.', 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(BlogPost $post, bool $full = false): array
    {
        $data = [
            'id' => $post->id,
            'title' => $post->title,
            'slug' => $post->slug,
            'status' => $post->status(),
            'url' => $post->url(),
            'published_at' => $post->published_at?->utc()->toIso8601String(),
            'excerpt' => $post->excerpt,
            'tags' => $post->tags ?? [],
            'cover_image_url' => $post->coverUrl(),
            'author' => $post->author?->name,
            'updated_at' => $post->updated_at?->utc()->toIso8601String(),
        ];

        if ($full) {
            return [
                ...$data,
                'body' => $post->body,
                'cover_alt' => $post->cover_alt,
                'seo_title' => $post->seo_title,
                'seo_description' => $post->seo_description,
                'reading_minutes' => $post->readingMinutes(),
                'created_at' => $post->created_at?->utc()->toIso8601String(),
            ];
        }

        return [...$data, 'body_preview' => Str::limit(trim((string) preg_replace('/\s+/', ' ', $post->body)), 160)];
    }
}
