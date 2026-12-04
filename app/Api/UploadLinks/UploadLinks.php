<?php

namespace App\Api\UploadLinks;

use App\Actions\Media\CompleteUpload;
use App\Actions\Media\DeleteMedia;
use App\Actions\Media\StartUpload;
use App\Api\ApiTime;
use App\Api\PublicId;
use App\Api\Resources\MediaResource;
use App\Entitlements\Entitlements;
use App\Entitlements\Feature;
use App\Enums\MediaStatus;
use App\Enums\TeamPermission;
use App\Exceptions\EntitlementException;
use App\Exceptions\MediaProblem;
use App\Models\ApiKey;
use App\Models\Media;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Hosted media upload links (docs/API.md E15, E16 and section 6.5): the
 * API or an agent makes a link, a person opens it in a browser and drops
 * files, and the files land in the workspace's media library.
 *
 * What the link is, and is not:
 *
 *   - Whoever holds it may add files to ONE workspace's library, up to the
 *     link's number of files and bytes, until it expires or is used up.
 *     Nothing else: it reads nothing but the files it took itself.
 *   - Files are uploaded as the member who made the link (the API key's
 *     member, or the MCP user), and that is checked on every file: the
 *     member must still be in the workspace with a role that uploads, the
 *     key must still be valid, and the plan must still include the API (or
 *     MCP). A link dies with its key.
 *   - The upload itself is the library's own multipart flow
 *     (App\Actions\Media): the same type and size checks, the same storage
 *     limit of the plan, the same processing.
 *
 * The token is stored hashed and is in the link only once, when it is made.
 */
final class UploadLinks
{
    /** Name of the route the link opens (routes/web.php). */
    public const ROUTE = 'upload-links.show';

    public function __construct(
        private StartUpload $start,
        private CompleteUpload $complete,
        private DeleteMedia $delete,
        private Entitlements $entitlements,
    ) {}

    /**
     * The numbers of config/api.php.
     *
     * @return array{default_files: int, max_files: int, default_minutes: int, min_minutes: int, max_minutes: int, max_total_bytes: int}
     */
    public static function bounds(): array
    {
        return [
            'default_files' => (int) config('api.upload_links.default_files', 10),
            'max_files' => (int) config('api.upload_links.max_files', 20),
            'default_minutes' => (int) config('api.upload_links.default_minutes', 30),
            'min_minutes' => (int) config('api.upload_links.min_minutes', 5),
            'max_minutes' => (int) config('api.upload_links.max_minutes', 120),
            'max_total_bytes' => (int) config('api.upload_links.max_total_bytes', 2 * 1024 ** 3),
        ];
    }

    /**
     * Make a link. The second value is its address, with the token: it
     * cannot be read back later.
     *
     * @param  ApiKey|null  $key  The API key that asks; null for MCP.
     * @param  string|null  $clientName  The connected app, for MCP.
     * @return array{0: UploadLink, 1: string}
     */
    public function create(Team $team, User $by, bool $livemode, ?ApiKey $key = null, ?string $clientName = null, ?int $maxFiles = null, ?int $minutes = null, ?int $maxTotalBytes = null): array
    {
        $bounds = self::bounds();
        $token = Str::random(48);

        $link = UploadLink::query()->create([
            'team_id' => $team->id,
            'created_by' => $by->id,
            'api_key_id' => $key?->id,
            'created_via' => $key === null ? UploadLink::VIA_MCP : UploadLink::VIA_API,
            'client_name' => $clientName === null ? null : Str::limit($clientName, 100, ''),
            'livemode' => $livemode,
            'token_hash' => self::hash($token),
            'max_files' => max(1, min($bounds['max_files'], $maxFiles ?? $bounds['default_files'])),
            'max_total_bytes' => max(1, min($bounds['max_total_bytes'], $maxTotalBytes ?? $bounds['max_total_bytes'])),
            'expires_at' => now()->addMinutes(max($bounds['min_minutes'], min($bounds['max_minutes'], $minutes ?? $bounds['default_minutes']))),
        ]);

        $url = route(self::ROUTE, ['link' => PublicId::encode(PublicId::UPLOAD_LINK, $link->id)]).'?t='.$token;

        return [$link->setRelation('team', $team), $url];
    }

    /**
     * A link of a workspace, for whoever made it to look at. Test keys see
     * test links and live keys live ones.
     */
    public function find(Team $team, ?string $id, bool $livemode): ?UploadLink
    {
        if ($id === null || ! Str::isUuid($id)) {
            return null;
        }

        return UploadLink::query()
            ->where('team_id', $team->id)
            ->where('livemode', $livemode)
            ->find(strtolower($id))
            ?->setRelation('team', $team);
    }

    /**
     * The link behind an address: its public ID and the token. Says only
     * "not found" for a wrong ID and for a wrong token alike.
     *
     * @throws UploadLinkClosed
     */
    public function open(mixed $publicId, mixed $token): UploadLink
    {
        $id = PublicId::uuid(PublicId::UPLOAD_LINK, $publicId);

        $link = $id === null || ! is_string($token) || $token === ''
            ? null
            : UploadLink::query()->with('team')->find($id);

        if ($link === null || ! hash_equals($link->token_hash, self::hash($token))) {
            throw new UploadLinkClosed(UploadLinkClosed::NOT_FOUND);
        }

        return $link;
    }

    /**
     * Why the link takes no new file, or null when it does.
     */
    public function refusal(UploadLink $link): ?string
    {
        return match (true) {
            $link->completed_at !== null => UploadLinkClosed::COMPLETED,
            $link->expires_at->isPast() => UploadLinkClosed::EXPIRED,
            $this->member($link) === null => UploadLinkClosed::REVOKED,
            default => null,
        };
    }

    /**
     * Remember that the page was opened.
     */
    public function markOpened(UploadLink $link): void
    {
        if ($link->opened_at === null) {
            $link->forceFill(['opened_at' => now()])->save();
        }
    }

    /**
     * Open an upload session for one more file. The answer is the media
     * row; its part addresses come from App\Media\MediaStorage.
     *
     * @throws UploadLinkClosed
     * @throws ValidationException when the link is full, or the file is not allowed
     * @throws EntitlementException when the workspace's storage cannot take it
     */
    public function start(UploadLink $link, string $filename, string $contentType, int $sizeBytes): Media
    {
        return DB::transaction(function () use ($link, $filename, $contentType, $sizeBytes) {
            // One file at a time per link: two that start together are counted one after the other.
            $link = UploadLink::query()->with('team')->lockForUpdate()->findOrFail($link->id);

            $reason = $this->refusal($link);

            if ($reason !== null) {
                throw new UploadLinkClosed($reason);
            }

            $member = $this->member($link) ?? throw new UploadLinkClosed(UploadLinkClosed::REVOKED);
            $taken = $this->counted($link);

            if ($taken->count() >= $link->max_files) {
                throw ValidationException::withMessages([
                    'filename' => $link->max_files === 1 ? 'This link takes one file, and it has it.' : "This link takes at most {$link->max_files} files.",
                ]);
            }

            if ((int) $taken->sum('size_bytes') + $sizeBytes > $link->max_total_bytes) {
                throw ValidationException::withMessages([
                    'size_bytes' => 'This file does not fit: the link takes '.self::readable($link->max_total_bytes).' in all.',
                ]);
            }

            $media = $this->start->handle($link->team, $member, $filename, $contentType, $sizeBytes);

            if (! $link->livemode) {
                $media->forceFill(['livemode' => false])->save();
            }

            $link->media()->attach($media->id);

            return $media;
        });
    }

    /**
     * Close a file's upload session. The link is used up once its last
     * file is in.
     *
     * @param  list<array{part_number: int, etag: string}>  $parts
     *
     * @throws UploadLinkClosed
     * @throws MediaProblem
     */
    public function complete(UploadLink $link, Media $media, array $parts): Media
    {
        // A file that was started in time may finish after the link ran out; nothing else may.
        if ($link->completed_at !== null) {
            throw new UploadLinkClosed(UploadLinkClosed::COMPLETED);
        }

        if ($this->member($link) === null) {
            throw new UploadLinkClosed(UploadLinkClosed::REVOKED);
        }

        $media = $this->complete->handle($media, $parts);

        $taken = $this->counted($link);

        if ($taken->count() >= $link->max_files && $taken->every(fn (Media $file) => $file->status !== MediaStatus::AwaitingUpload)) {
            $this->finish($link);
        }

        return $media;
    }

    /**
     * Take back a file the person added by mistake, or stop one that is
     * still uploading. Its space goes back to the workspace.
     *
     * @throws UploadLinkClosed
     * @throws MediaProblem when a post already uses the file
     */
    public function discard(UploadLink $link, Media $media): void
    {
        $reason = $this->refusal($link);

        // A link that ran out, was revoked or is used up no longer deletes
        // what it brought in. The one exception: an upload that was still
        // on its way when the link ran out may be stopped.
        $stopsUnfinished = $reason === UploadLinkClosed::EXPIRED && $media->status === MediaStatus::AwaitingUpload;

        if ($reason !== null && ! $stopsUnfinished) {
            throw new UploadLinkClosed($reason);
        }

        $this->delete->handle($media);
    }

    /**
     * "Done": the link is used up and takes nothing more.
     */
    public function finish(UploadLink $link): UploadLink
    {
        if ($link->completed_at === null) {
            $link->forceFill(['completed_at' => now()])->save();
        }

        return $link;
    }

    /**
     * One file of the link, by its public ID.
     */
    public function file(UploadLink $link, mixed $publicId): ?Media
    {
        $id = PublicId::uuid(PublicId::MEDIA, $publicId);

        return $id === null ? null : $link->media()->with(['thumbnail', 'team'])->where('media.id', $id)->first();
    }

    /**
     * The files that reached the library through the link: uploaded all
     * the way, whether they are still being checked, ready or refused.
     *
     * @return Collection<int, Media>
     */
    public function arrived(UploadLink $link): Collection
    {
        return $link->media()
            ->where('media.status', '!=', MediaStatus::AwaitingUpload->value)
            ->with(['thumbnail', 'uploader:id,name', 'team'])
            ->get();
    }

    /**
     * The UploadLink object of the API (docs/API.md section 4.4).
     *
     * @param  string|null  $url  Only known when the link is made.
     * @return array<string, mixed>
     */
    public function present(UploadLink $link, ?string $url = null): array
    {
        return [
            'id' => PublicId::encode(PublicId::UPLOAD_LINK, $link->id),
            // The address holds the token, which is not stored: it is given once, when the link is made.
            'url' => $url,
            'status' => $link->status(),
            'livemode' => $link->livemode,
            'max_files' => $link->max_files,
            'max_total_bytes' => $link->max_total_bytes,
            'media' => array_values($this->arrived($link)->map(fn (Media $media) => MediaResource::present($media))->all()),
            'expires_at' => ApiTime::format($link->expires_at),
            'opened_at' => ApiTime::format($link->opened_at),
            'completed_at' => ApiTime::format($link->completed_at),
            'created_at' => ApiTime::format($link->created_at),
        ];
    }

    /**
     * The files that count against the link: everything it took that was
     * not refused and is still in the library.
     *
     * @return Collection<int, Media>
     */
    public function counted(UploadLink $link): Collection
    {
        return $link->media()->where('media.status', '!=', MediaStatus::Failed->value)->get();
    }

    /**
     * The member files are uploaded as, or null when the link has lost its
     * right to upload: the member left, was suspended or may no longer
     * upload; the key was revoked, deleted or ran out; or the plan no
     * longer includes what the link was made through.
     */
    private function member(UploadLink $link): ?User
    {
        $member = $link->creator;

        if ($member === null || $member->isSuspended() || ! $member->hasTeamPermission($link->team, TeamPermission::UploadMedia)) {
            return null;
        }

        if ($link->created_via === UploadLink::VIA_API) {
            $key = $link->key;

            if ($key === null || $key->isRevoked() || $key->isExpired()) {
                return null;
            }
        }

        $feature = $link->created_via === UploadLink::VIA_API ? Feature::Api : Feature::Mcp;

        return $this->entitlements->for($link->team)->allows($feature) ? $member : null;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function readable(int $bytes): string
    {
        return $bytes >= 1024 ** 3
            ? rtrim(rtrim(number_format($bytes / 1024 ** 3, 1), '0'), '.').' GB'
            : max(1, (int) round($bytes / 1024 ** 2)).' MB';
    }
}
