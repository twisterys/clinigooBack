<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * List the authenticated user's notifications (newest first) + unread count.
     */
    public function index(Request $request): JsonResponse
    {
        $userId = (int) auth()->id();
        $limit = min(max((int) $request->query('limit', 50), 1), 100);

        $notifications = AppNotification::where('user_id', $userId)
            ->latest('id')
            ->limit($limit)
            ->get();

        $unreadCount = AppNotification::where('user_id', $userId)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'items' => $notifications
                ->map(fn (AppNotification $n) => $n->toApiArray())
                ->values()
                ->all(),
            'unread_count' => $unreadCount,
        ]);
    }

    /**
     * Lightweight endpoint returning only the unread notification count.
     */
    public function unreadCount(): JsonResponse
    {
        $unreadCount = AppNotification::where('user_id', (int) auth()->id())
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'unread_count' => $unreadCount,
        ]);
    }

    /**
     * Mark all unread notifications for the authenticated user as read.
     */
    public function markAllRead(): JsonResponse
    {
        AppNotification::where('user_id', (int) auth()->id())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'message' => 'Toutes les notifications ont été marquées comme lues.',
            'unread_count' => 0,
        ]);
    }

    /**
     * Mark a single notification as read.
     */
    public function markRead(AppNotification $notification): JsonResponse
    {
        if ((int) $notification->user_id !== (int) auth()->id()) {
            return response()->json(
                ['message' => 'Notification introuvable ou accès refusé.'],
                403,
            );
        }

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        $unreadCount = AppNotification::where('user_id', (int) auth()->id())
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'notification' => $notification->toApiArray(),
            'unread_count' => $unreadCount,
        ]);
    }
}
