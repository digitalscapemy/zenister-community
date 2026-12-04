<?php

namespace App\Http\Requests\Posts;

use App\Models\Post;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The composer's save (create a draft, or autosave changes). Only the shape
 * is checked here: a draft may be saved with anything wrong with its
 * content. Who may save, and which channels and files may be used, is
 * decided by App\Actions\Posts\SavePost.
 */
class SavePostRequest extends FormRequest
{
    /** Longest text accepted for one post or thread part; platforms allow far less. */
    public const MAX_TEXT = 100_000;

    public const MAX_MEDIA = 20;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'text' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_TEXT],
            ...self::media('media'),

            'chain' => ['sometimes', 'array', 'max:'.Post::MAX_CHAIN_PARTS],
            'chain.*' => ['array'],
            'chain.*.text' => ['nullable', 'string', 'max:'.self::MAX_TEXT],
            ...self::media('chain.*.media'),

            'after_publish' => ['sometimes', 'nullable', 'array'],
            'after_publish.first_comment' => ['nullable', 'array'],
            'after_publish.first_comment.text' => ['required_with:after_publish.first_comment', 'string', 'max:10000'],
            'after_publish.repost_after_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'after_publish.delete_after' => ['nullable', 'array'],
            'after_publish.delete_after.at' => ['nullable', 'date'],
            'after_publish.delete_after.days' => ['nullable', 'integer', 'min:1', 'max:365'],

            'targets' => ['sometimes', 'array', 'max:50'],
            'targets.*' => ['array'],
            'targets.*.channel_id' => ['required', 'uuid', 'distinct'],
            'targets.*.text' => ['nullable', 'string', 'max:'.self::MAX_TEXT],
            'targets.*.media' => ['nullable', 'array', 'max:'.self::MAX_MEDIA],
            'targets.*.media.*.media_id' => ['required', 'uuid'],
            'targets.*.media.*.alt_text' => ['nullable', 'string', 'max:2000'],
            'targets.*.options' => ['nullable', 'array'],
            'targets.*.post_type' => ['nullable', 'string', 'max:50'],
            'targets.*.scheduled_at' => ['nullable', 'string', 'max:40'],

            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'revision' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function media(string $key): array
    {
        return [
            $key => ['sometimes', 'array', 'max:'.self::MAX_MEDIA],
            "{$key}.*.media_id" => ['required', 'uuid'],
            "{$key}.*.alt_text" => ['nullable', 'string', 'max:2000'],
        ];
    }
}
