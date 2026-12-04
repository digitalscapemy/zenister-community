<?php

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Notifications\NotificationCentre;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The notification panel behind the bell, as JSON: the signed-in person's
 * notifications newest first, and marking them read. Nothing here takes a
 * user or a workspace from the request: it is always the person's own.
 */
class NotificationController extends Controller
{
    public function index(Request $request, NotificationCentre $centre): JsonResponse
    {
        $cursor = $request->query('cursor');

        return response()->json($centre->page(
            $request->user(),
            is_string($cursor) && $cursor !== '' ? $cursor : null,
        ));
    }

    /**
     * Mark one as read. Someone else's notification is a 404, like one that does not exist.
     */
    public function read(Request $request, string $notification, NotificationCentre $centre): JsonResponse
    {
        abort_unless(Str::isUuid($notification) && $centre->markRead($request->user(), $notification), 404);

        return response()->json(['unread' => $centre->unreadCount($request->user())]);
    }

    public function readAll(Request $request, NotificationCentre $centre): JsonResponse
    {
        $centre->markAllRead($request->user());

        return response()->json(['unread' => 0]);
    }
}
