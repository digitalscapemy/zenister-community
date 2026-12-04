<?php

namespace App\Enums;

/**
 * What a media file is. See docs/DATA-MODEL.md section 3.4.
 *
 * Which file types belong to which kind, and how large each may be, is in
 * config/media.php.
 */
enum MediaKind: string
{
    case Image = 'image';
    case Video = 'video';
    case Gif = 'gif';
    case Document = 'document';

    /**
     * The kind a file type belongs to, or null when the type is not allowed.
     */
    public static function forMime(string $mime): ?self
    {
        foreach (self::cases() as $kind) {
            if (array_key_exists($mime, $kind->mimes())) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Every file type that may be uploaded.
     *
     * @return list<string>
     */
    public static function allowedMimes(): array
    {
        $mimes = [];

        foreach (self::cases() as $kind) {
            $mimes = [...$mimes, ...array_keys($kind->mimes())];
        }

        return $mimes;
    }

    /**
     * The allowed file types of this kind, each with its file extension.
     *
     * @return array<string, string>
     */
    public function mimes(): array
    {
        /** @var array<string, string> $mimes */
        $mimes = (array) config("media.kinds.{$this->value}.mimes", []);

        return $mimes;
    }

    /**
     * The largest file of this kind, in bytes.
     */
    public function maxBytes(): int
    {
        return (int) config("media.kinds.{$this->value}.max_bytes", 0);
    }

    public function label(): string
    {
        return match ($this) {
            self::Image => 'Image',
            self::Video => 'Video',
            self::Gif => 'GIF',
            self::Document => 'Document',
        };
    }
}
