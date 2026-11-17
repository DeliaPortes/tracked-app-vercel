<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $notifications = $this->visibleNotifications($request)
            ->orderByDesc('id')
            ->get();

        return response()->json($notifications->map(function (object $notification): array {
            $record = (array) $notification;
            $record['read'] = (bool) $record['is_read'];
            unset($record['is_read']);

            return $record;
        }));
    }

    public function markRead(Request $request): JsonResponse
    {
        $this->visibleNotifications($request)->update(['is_read' => true]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }

    private function visibleNotifications(Request $request): Builder
    {
        $user = $request->user();

        return DB::table('notifications')
            ->where(function (Builder $query) use ($user): void {
                $query->where('user_id', $user->id)
                    ->orWhere(function (Builder $legacy) use ($user): void {
                        $legacy->whereNull('user_id')
                            ->whereIn('role', ['all', $user->role]);
                    });
            })
            ->where(function (Builder $query): void {
                $query->whereNull('type')
                    ->orWhereRaw('LOWER(type) NOT IN (?, ?, ?)', ['message', 'messages', 'new_message']);
            })
            ->whereRaw("LOWER(COALESCE(title, '')) NOT LIKE ?", ['message%'])
            ->whereRaw("LOWER(COALESCE(title, '')) NOT LIKE ?", ['new message%'])
            ->whereRaw("LOWER(COALESCE(body, '')) NOT LIKE ?", ['%new message%'])
            ->whereRaw("LOWER(COALESCE(body, '')) NOT LIKE ?", ['%message from%'])
            ->whereRaw("LOWER(COALESCE(body, '')) NOT LIKE ?", ['%message received%'])
            ->whereRaw("LOWER(COALESCE(body, '')) NOT LIKE ?", ['%message sent%']);
    }
}
