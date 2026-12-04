<?php

namespace App\Media;

use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Models\Media;
use App\Models\User;

/**
 * The Media object as the browser gets it. Same field names as the public
 * API's Media object (docs/API.md section 4.4), plus what the library UI
 * needs: alt text, the uploader, and whether the viewer may change it.
 *
 * `url` and `thumbnail_url` are short-lived signed addresses, and only
 * given for media that is ready.
 */
class MediaPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function present(Media $media, ?User $viewer = null): array
    {
        $ready = $media->status === MediaStatus::Ready;

        return [
            'id' => $media->id,
            'status' => $media->status->value,
            'kind' => $media->kind,
            'filename' => $media->original_name,
            'content_type' => $media->mime,
            'size_bytes' => $media->size_bytes,
            'width' => $media->width,
            'height' => $media->height,
            'duration_ms' => $media->duration_ms,
            'alt_text' => $media->alt_text,
            'url' => $ready ? $media->temporaryUrl() : null,
            'thumbnail_url' => $ready ? $media->thumbnailUrl() : null,
            'error' => $media->status === MediaStatus::Failed ? [
                'code' => (string) $media->error_code,
                'message' => MediaFailure::message((string) $media->error_code),
            ] : null,
            'uploaded_by' => $media->uploader === null ? null : [
                'id' => $media->uploader->id,
                'name' => $media->uploader->name,
            ],
            'can_manage' => $viewer !== null && self::canManage($viewer, $media),
            'created_at' => $media->created_at?->toIso8601String(),
            'updated_at' => $media->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Whether a member may edit the alt text of, or delete, a media item:
     * their own uploads if they may upload at all, anyone's if they may
     * manage other members' drafts (Editor and up).
     */
    public static function canManage(User $user, Media $media): bool
    {
        $team = $media->team;

        if ($user->hasTeamPermission($team, TeamPermission::ManageAnyDraft)) {
            return true;
        }

        return $media->uploaded_by === $user->id && $user->hasTeamPermission($team, TeamPermission::UploadMedia);
    }
}
