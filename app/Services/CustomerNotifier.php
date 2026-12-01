<?php

namespace App\Services;

use App\Jobs\SendPushNotification;
use App\Models\UserNotification;
use App\Services\Push\PushSender;

/**
 * Saves an in-app notification for a customer and sends it as a push to
 * their signed-in phones. Never throws: a failed notification must never
 * break the money movement or check behind it.
 */
class CustomerNotifier
{
    public static function send(int $userId, string $type, string $title, string $body, array $data = []): void
    {
        $notification = null;

        try {
            $notification = UserNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => mb_substr($title, 0, 120),
                'body' => mb_substr($body, 0, 500),
                'data' => $data ?: null,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            if (app(PushSender::class)->configured()) {
                // After the database commit, so a rolled-back payment never sends a push.
                SendPushNotification::dispatch($userId, mb_substr($title, 0, 120), mb_substr($body, 0, 500), [
                    'type' => $type,
                    'notification_id' => $notification?->id,
                ] + $data)->afterCommit();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function money(float|string $amount, string $currency = 'NGN'): string
    {
        $symbol = strtoupper($currency) === 'USD' ? '$' : '₦';

        return $symbol . number_format((float) $amount, 2);
    }
}
