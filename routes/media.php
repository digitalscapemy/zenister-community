<?php

use App\Http\Controllers\Media\MediaFileController;
use Illuminate\Support\Facades\Route;

/*
| The local media disk's stand-in for R2's presigned addresses. Loaded by
| MediaServiceProvider without the "web" middleware group: no session, no
| CSRF. Each address is signed and expires; the signature is the permission.
| The workspace's own media routes are in routes/web.php.
*/

Route::middleware(['signed', 'throttle:1200,1'])->prefix('_media')->group(function () {
    Route::get('files/{path}', [MediaFileController::class, 'show'])
        ->where('path', '.*')
        ->name('media.file');

    Route::put('parts/{media}/{part}', [MediaFileController::class, 'storePart'])
        ->whereUuid('media')
        ->whereNumber('part')
        ->name('media.upload-part');
});
