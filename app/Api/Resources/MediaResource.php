<?php

namespace App\Api\Resources;

use App\Api\ApiTime;
use App\Api\PublicId;
use App\Media\MediaPresenter;
use App\Models\Media;

/**
 * The Media object of the public API (docs/API.md section 4.4). Built from
 * the same presenter the app's media library uses, without the fields that
 * only its screens need.
 */
final class MediaResource
{
    /**
     * @return array<string, mixed>
     */
    public static function present(Media $media): array
    {
        $data = MediaPresenter::present($media);

        return [
            'id' => PublicId::encode(PublicId::MEDIA, $media->id),
            'status' => $data['status'],
            'kind' => $data['kind'],
            'filename' => $data['filename'],
            'content_type' => $data['content_type'],
            'size_bytes' => $data['size_bytes'],
            'width' => $data['width'],
            'height' => $data['height'],
            'duration_ms' => $data['duration_ms'],
            'alt_text' => $data['alt_text'],
            'url' => $data['url'],
            'thumbnail_url' => $data['thumbnail_url'],
            'error' => $data['error'],
            'created_at' => ApiTime::format($media->created_at),
            'updated_at' => ApiTime::format($media->updated_at),
        ];
    }
}
