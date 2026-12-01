<?php

namespace App\Services\Push;

use App\Models\Device;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sends push notifications to a customer's signed-in phones.
 *
 * Only phones that still have a sign-in token get pushes, so a phone that was
 * signed out (sign out, "sign out other devices", password change, account
 * closed) stops getting them straight away. Tokens Firebase says are dead are
 * removed.
 */
class PushSender
{
    private ?Messaging $messaging = null;

    public function configured(): bool
    {
        return (string) config('push.credentials_base64') !== '';
    }

    /** @return int how many phones it was sent to */
    public function sendToUser(int $userId, string $title, string $body, array $data = []): int
    {
        if (!$this->configured()) {
            return 0;
        }

        $signedIn = PersonalAccessToken::where('tokenable_type', \App\Models\User::class)
            ->where('tokenable_id', $userId)
            ->pluck('name');

        $tokens = Device::where('user_id', $userId)
            ->whereIn('device_id', $signedIn)
            ->whereNotNull('push_token')
            ->pluck('push_token')
            ->unique()
            ->values()
            ->all();

        if ($tokens === []) {
            return 0;
        }

        $message = CloudMessage::new()
            ->withNotification(Notification::create($title, $body))
            ->withData(array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $data))
            ->withAndroidConfig(AndroidConfig::fromArray([
                'priority' => 'high',
                'notification' => ['channel_id' => config('push.android_channel'), 'sound' => 'default'],
            ]))
            ->withApnsConfig(ApnsConfig::fromArray([
                'payload' => ['aps' => ['sound' => 'default']],
            ]));

        $report = $this->messaging()->sendMulticast($message, $tokens);

        $dead = array_merge($report->invalidTokens(), $report->unknownTokens());
        if ($dead !== []) {
            Device::whereIn('push_token', $dead)->update(['push_token' => null, 'push_token_updated_at' => now()]);
        }

        return $report->successes()->count();
    }

    private function messaging(): Messaging
    {
        if ($this->messaging === null) {
            $json = json_decode((string) base64_decode((string) config('push.credentials_base64'), true), true);

            if (!is_array($json)) {
                throw new \RuntimeException('FIREBASE_CREDENTIALS_BASE64 is not valid base64 JSON.');
            }

            $this->messaging = (new Factory())->withServiceAccount($json)->createMessaging();
        }

        return $this->messaging;
    }
}
