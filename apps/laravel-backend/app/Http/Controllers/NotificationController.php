<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

class NotificationController
{
    /** Unread count for the bell: notifications newer than the user's last read time. */
    public function count(Request $request): Response
    {
        $total = Notification::query()->where('organization_id', $request->attributes->get('organization')->id)
            ->where('created_at', '>', $this->lastRead($request->user()))->count();

        return response()->json(['total' => $total])->header('Cache-Control', 'no-store');
    }

    /** The latest ten notifications. Opening the list marks everything as read. */
    public function list(Request $request): Response
    {
        $user = $request->user();
        $lastRead = $this->lastRead($user);
        User::query()->whereKey($user->id)->update(['last_read_notifications' => now()->format('Y-m-d H:i:s.v')]);

        $notifications = Notification::query()->where('organization_id', $request->attributes->get('organization')->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get(['created_at', 'content']);

        return response()->json([
            'lastReadNotifications' => $lastRead->toISOString(),
            'notifications' => $notifications->map(static fn (Notification $notification) => [
                'createdAt' => $notification->created_at->toISOString(), 'content' => $notification->content,
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    private function lastRead(User $user): Carbon
    {
        $value = User::query()->whereKey($user->id)->value('last_read_notifications');

        return $value ? Carbon::parse($value) : now();
    }
}
