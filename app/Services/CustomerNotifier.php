<?php

namespace App\Services;

use App\Models\UserNotification;

/**
 * Saves an in-app notification for a customer. Never throws: a failed
 * notification must never break the money movement or check behind it.
 *
 * Push notifications (Firebase) will hang off send() later.
 */
class CustomerNotifier
{
    public static function send(int $userId, string $type, string $title, string $body, array $data = []): void
    {
        try {
            UserNotification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => mb_substr($title, 0, 120),
                'body' => mb_substr($body, 0, 500),
                'data' => $data ?: null,
            ]);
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
