<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Account\RequestDataExport;
use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Models\DataExport;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings, Profile, "Your data": ask for a copy of your data and download
 * it (PDPA: right of access).
 */
class DataExportController extends Controller
{
    /**
     * What the Profile page shows: the newest request and whether another can be made.
     *
     * @return array{status: string|null, requested_at: string|null, expires_at: string|null, size_bytes: int|null, download_url: string|null, can_request: bool, next_request_at: string|null}
     */
    public static function summary(User $user, RequestDataExport $requests): array
    {
        $next = $requests->nextAllowedAt($user);
        $export = DataExport::query()->where('user_id', $user->id)->latest('created_at')->first();
        $downloadable = $export !== null && $export->isDownloadable();

        return [
            'status' => match (true) {
                $export === null => null,
                $export->status === DataExport::READY && ! $downloadable => DataExport::EXPIRED,
                default => $export->status,
            },
            'requested_at' => $export?->created_at?->toIso8601String(),
            'expires_at' => $export?->expires_at?->toIso8601String(),
            'size_bytes' => $export?->size_bytes,
            // Signed and short-lived, and the route also checks who is signed in.
            'download_url' => $downloadable
                ? URL::temporarySignedRoute('data-export.download', now()->addMinutes(30), ['export' => $export->id])
                : null,
            'can_request' => $next === null,
            'next_request_at' => $next?->toIso8601String(),
        ];
    }

    public function store(Request $request, RequestDataExport $requests): RedirectResponse
    {
        $export = $requests->handle($request->user());

        Inertia::flash('toast', $export === null
            ? ['type' => 'error', 'message' => __('You asked for an export recently. Try again later.')]
            : ['type' => 'success', 'message' => __('We are preparing your data. You will get an email when it is ready.')]);

        return to_route('profile.edit');
    }

    public function download(Request $request, string $export): StreamedResponse
    {
        // Someone else's export and one that does not exist look the same.
        $found = preg_match('/^[0-9a-f-]{36}$/i', $export) === 1
            ? DataExport::query()->where('user_id', $request->user()->id)->whereKey($export)->first()
            : null;

        abort_if($found === null, 404);
        abort_unless($found->isDownloadable() && Storage::disk($found->disk)->exists((string) $found->path), 410, __('This export is no longer available. Ask for a new one.'));

        $found->forceFill(['downloaded_at' => now()])->save();

        Audit::record('account.data_export.downloaded', $found);

        return Storage::disk($found->disk)->download((string) $found->path, 'zenister-data-export-'.$found->created_at?->format('Y-m-d').'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
