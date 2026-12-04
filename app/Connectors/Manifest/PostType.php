<?php

namespace App\Connectors\Manifest;

use App\Connectors\Runtime\PublishRequest;

/**
 * One kind of post a platform accepts (feed, reel, story, article, ...) and
 * its limits. Reference values from the product spec section 4.5; the
 * account's own limits (`Publisher::channelLimits()`) win over these.
 */
final readonly class PostType
{
    public const CHARS = 'chars';

    public const GRAPHEMES = 'graphemes';

    public const BYTES = 'bytes';

    /** X's weighted count: URLs are 23, emoji and CJK are 2. See WeightedText. */
    public const WEIGHTED = 'weighted';

    /**
     * @param  int|null  $textMax  Null = no practical limit.
     * @param  string  $countBy  How the platform counts text: chars, graphemes, bytes or weighted.
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?int $textMax = null,
        public string $countBy = self::CHARS,
        public bool $textRequired = false,
        public int $mediaMin = 0,
        public int $mediaMax = 0,
    ) {}

    public function textLength(string $text): int
    {
        return match ($this->countBy) {
            self::BYTES => strlen($text),
            self::GRAPHEMES => grapheme_strlen($text) ?: 0,
            self::WEIGHTED => WeightedText::length($text),
            default => mb_strlen($text),
        };
    }

    /**
     * What is wrong with a request for this post type. Empty = it fits.
     *
     * @param  array<string, mixed>  $channelLimits  From `Publisher::channelLimits()`; `text_max` replaces the default, `media_max` lowers the number of files (0 = this account cannot take media) and `media_note` says why.
     * @return list<array{code: string, message: string}>
     */
    public function violations(PublishRequest $request, array $channelLimits = []): array
    {
        $problems = [];
        $textMax = isset($channelLimits['text_max']) ? (int) $channelLimits['text_max'] : $this->textMax;

        if (isset($channelLimits['media_max']) && (int) $channelLimits['media_max'] < $this->mediaMax && count($request->media) > (int) $channelLimits['media_max']) {
            $limit = (int) $channelLimits['media_max'];

            $problems[] = ['code' => 'too_many_media', 'message' => is_string($channelLimits['media_note'] ?? null)
                ? $channelLimits['media_note']
                : ($limit === 0 ? 'This account cannot take media.' : "This account can take at most {$limit} media file(s) per post.")];
        }
        $length = $this->textLength($request->text);

        if ($this->textRequired && trim($request->text) === '') {
            $problems[] = ['code' => 'text_required', 'message' => 'This post needs text.'];
        }

        if ($textMax !== null && $length > $textMax) {
            $problems[] = ['code' => 'text_too_long', 'message' => "The text is {$length} long; the limit is {$textMax}."];
        }

        $count = count($request->media);

        if ($count < $this->mediaMin) {
            $problems[] = ['code' => 'media_required', 'message' => "This post needs at least {$this->mediaMin} media file(s)."];
        }

        if ($count > $this->mediaMax) {
            $problems[] = ['code' => 'too_many_media', 'message' => $this->mediaMax === 0
                ? 'Media is not supported for this kind of post yet.'
                : "This post can have at most {$this->mediaMax} media file(s)."];
        }

        return $problems;
    }

    /**
     * @return array{key: string, label: string, text_max: int|null, count_by: string, text_required: bool, media_min: int, media_max: int}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'text_max' => $this->textMax,
            'count_by' => $this->countBy,
            'text_required' => $this->textRequired,
            'media_min' => $this->mediaMin,
            'media_max' => $this->mediaMax,
        ];
    }
}
