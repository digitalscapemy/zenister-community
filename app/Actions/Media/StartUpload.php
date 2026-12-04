<?php

namespace App\Actions\Media;

use App\Entitlements\Entitlements;
use App\Entitlements\Limit;
use App\Enums\MediaKind;
use App\Enums\MediaStatus;
use App\Exceptions\PlanLimitReached;
use App\Media\MediaStorage;
use App\Models\Media;
use App\Models\Team;
use App\Models\User;
use App\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Open an upload session: check the claimed type and size, set the space
 * aside in the workspace's storage, and hand back the media row the parts
 * are uploaded for.
 *
 * The claim is only a first filter. The file's real type and size are
 * checked again from its bytes when the upload completes (ProcessMedia).
 */
class StartUpload
{
    public function __construct(
        private MediaStorage $storage,
        private Entitlements $entitlements,
    ) {}

    /**
     * @throws ValidationException when the type is not allowed or the file is too large
     * @throws PlanLimitReached when the workspace's storage cannot take it
     */
    public function handle(Team $team, User $user, string $filename, string $contentType, int $sizeBytes): Media
    {
        $kind = MediaKind::forMime(Str::lower(trim($contentType)));

        if ($kind === null) {
            throw ValidationException::withMessages([
                'content_type' => 'This file type is not supported. Upload a JPEG, PNG, WebP or GIF image, an MP4, MOV or WebM video, or a PDF.',
            ]);
        }

        if ($sizeBytes > $kind->maxBytes()) {
            throw ValidationException::withMessages([
                'size_bytes' => sprintf('%s files can be up to %s.', $kind->label(), self::readableSize($kind->maxBytes())),
            ]);
        }

        $contentType = Str::lower(trim($contentType));

        $media = DB::transaction(function () use ($team, $user, $filename, $contentType, $sizeBytes, $kind) {
            $this->reserve($team, $sizeBytes);

            return Media::query()->create([
                'team_id' => $team->id,
                'uploaded_by' => $user->id,
                'origin' => 'upload',
                'kind' => $kind->value,
                'status' => MediaStatus::AwaitingUpload,
                'storage_key' => $this->storage->newKey($team->id, $kind->mimes()[$contentType]),
                'original_name' => self::cleanName($filename),
                'mime' => $contentType,
                'size_bytes' => $sizeBytes,
                'upload_expires_at' => now()->addMinutes((int) config('media.upload_ttl')),
            ]);
        });

        $this->entitlements->forget($team);

        try {
            $media->forceFill(['upload_id' => $this->storage->startUpload($media)])->save();
        } catch (Throwable $e) {
            // Storage is unreachable: give the space back.
            $media->delete();
            $this->entitlements->forget($team);

            throw $e;
        }

        return $media;
    }

    /**
     * Make sure `$bytes` more fit into the workspace's storage. Run inside
     * a transaction: the workspace row is locked first, so two uploads that
     * start together are counted one after the other and cannot both take
     * the last free space.
     *
     * @throws PlanLimitReached
     */
    public function reserve(Team $team, int $bytes, ?Media $except = null): void
    {
        Team::query()->whereKey($team->id)->lockForUpdate()->first();

        $allowed = $this->entitlements->for($team)->limit(Limit::MediaStorage);

        if ($allowed === null) {
            return;
        }

        $used = (int) Media::query()
            ->where('team_id', $team->id)
            ->countedForStorage()
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->sum(DB::raw(Media::STORAGE_BYTES));

        if ($used + $bytes > $allowed) {
            // Outbound webhook `usage.limit_reached`.
            app(WebhookEvents::class)->usageLimitReached($team->id, Limit::MediaStorage, $used, $allowed);

            throw new PlanLimitReached(Limit::MediaStorage, $used, $allowed);
        }
    }

    /**
     * The file's name without any path, control characters or excess length.
     */
    private static function cleanName(string $filename): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $filename)));
        $name = trim($name);

        return $name === '' ? 'untitled' : Str::limit($name, 200, '');
    }

    private static function readableSize(int $bytes): string
    {
        return $bytes >= 1024 ** 3
            ? rtrim(rtrim(number_format($bytes / 1024 ** 3, 1), '0'), '.').' GB'
            : (int) round($bytes / 1024 ** 2).' MB';
    }
}
