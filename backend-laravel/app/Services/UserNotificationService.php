<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use Illuminate\Support\Facades\DB;

class UserNotificationService
{
    public function notifyUsers(
        iterable $userIds,
        string $title,
        string $body,
        string $type = 'normal',
    ): void {
        $ids = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }

        $users = DB::table('users')->whereIn('id', $ids)->get(['id', 'role']);
        foreach ($users as $user) {
            DB::table('notifications')->insert([
                'title' => $title,
                'body' => $body,
                'time' => now('Asia/Manila')->format('h:i A'),
                'type' => $type,
                'is_read' => false,
                'role' => $user->role,
                'user_id' => $user->id,
            ]);

            DB::table('device_tokens')
                ->where('user_id', $user->id)
                ->pluck('id')
                ->each(fn ($deviceId) => SendPushNotification::dispatch(
                    (int) $deviceId,
                    $title,
                    mb_strimwidth($body, 0, 180, '…')
                )->afterCommit());
        }
    }
}
