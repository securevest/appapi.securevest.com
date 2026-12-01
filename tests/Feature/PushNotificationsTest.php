<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Jobs\SendPushNotification;
use App\Models\Device;
use App\Models\User;
use App\Services\CustomerNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class PushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    /** @return array{0: User, 1: string} */
    private function signedIn(string $deviceId): array
    {
        $suffix = Str::lower(Str::random(6));
        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);
        $user->forceFill(['status' => 'active'])->save();

        Device::create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'platform' => 'ios',
            'device_model' => 'iPhone18,1',
            'is_trusted' => true,
            'last_used_at' => now(),
        ]);

        return [$user->fresh(), $user->createToken($deviceId)->plainTextToken];
    }

    public function test_phone_saves_its_token_and_a_shared_phone_moves_it(): void
    {
        [$ada, $adaToken] = $this->signedIn('phone-1');
        [$ben, $benToken] = $this->signedIn('phone-1-ben');

        $this->withToken($adaToken)->postJson('/api/device/push-token', ['token' => str_repeat('a', 40)])->assertOk();
        $this->assertSame(str_repeat('a', 40), Device::where('user_id', $ada->id)->value('push_token'));

        // Ben signs in on the same physical phone: the token moves to him.
        // (Tests reuse one app, so forget Ada's sign-in before Ben's request.)
        app('auth')->forgetGuards();
        $this->withToken($benToken)->postJson('/api/device/push-token', ['token' => str_repeat('a', 40)])->assertOk();
        $this->assertNull(Device::where('user_id', $ada->id)->value('push_token'));

        $this->withToken($benToken)->deleteJson('/api/device/push-token')->assertOk();
        $this->assertNull(Device::where('user_id', $ben->id)->value('push_token'));
    }

    public function test_notifications_queue_a_push_only_when_firebase_is_set_up(): void
    {
        [$user] = $this->signedIn('phone-2');
        Queue::fake();

        config(['push.credentials_base64' => '']);
        CustomerNotifier::send($user->id, 'account', 'Hello', 'No push yet');
        Queue::assertNothingPushed();

        config(['push.credentials_base64' => base64_encode('{"type":"service_account"}')]);
        CustomerNotifier::send($user->id, 'money_in', 'Money received', '₦5,000.00 was added.', ['amount' => 5000]);

        Queue::assertPushed(SendPushNotification::class, fn ($job) => $job->userId === $user->id
            && $job->title === 'Money received'
            && $job->data['type'] === 'money_in');
    }
}
