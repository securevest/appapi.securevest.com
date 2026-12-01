<?php

namespace App\Http\Controllers;

use App\Models\UserNotification;
use Illuminate\Http\Request;

/**
 * The customer's in-app notifications.
 *
 *   GET  notifications?page=          newest first, 20 a page, plus unread_count
 *   GET  notifications/unread-count   for the bell badge
 *   POST notifications/{id}/read
 *   POST notifications/read-all
 */
class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $page = UserNotification::where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(20, ['id', 'type', 'title', 'body', 'data', 'read_at', 'created_at']);

        return response()->json([
            'notifications' => $page,
            'unread_count' => $this->unread($user->id),
        ]);
    }

    public function unreadCount(Request $request)
    {
        return response()->json(['unread_count' => $this->unread($request->user()->id)]);
    }

    public function read(Request $request, int $id)
    {
        $notification = UserNotification::where('user_id', $request->user()->id)->findOrFail($id);

        if (!$notification->read_at) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['unread_count' => $this->unread($request->user()->id)]);
    }

    public function readAll(Request $request)
    {
        UserNotification::where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['unread_count' => 0]);
    }

    private function unread(int $userId): int
    {
        return UserNotification::where('user_id', $userId)->whereNull('read_at')->count();
    }
}
