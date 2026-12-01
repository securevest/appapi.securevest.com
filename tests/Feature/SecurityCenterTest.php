<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Device;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityCenterTest extends TestCase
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

    private function customer(): User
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

        $user->forceFill(['status' => 'active', 'tier' => 1, 'pin' => '1357', 'pin_set_at' => now()])->save();

        return $user->fresh();
    }

    public function test_security_center_shows_status_devices_and_activity(): void
    {
        $user = $this->customer();
        $token = $user->createToken('phone')->plainTextToken;

        Device::create(['user_id' => $user->id, 'device_id' => 'abc', 'platform' => 'ios', 'device_model' => 'iPhone16,1', 'last_used_at' => now()]);

        ActivityLogger::log(userId: $user->id, action: 'login', description: 'Signed in');
        ActivityLogger::log(userId: $user->id, action: 'new_device_login', description: 'New device');
        ActivityLogger::log(userId: $user->id, action: 'savings_plan_created', description: 'Not security');

        $this->withToken($token)->getJson('/api/security')
            ->assertOk()
            ->assertJsonPath('pin_set', true)
            ->assertJsonPath('tier', 1)
            ->assertJsonPath('active_sessions', 1)
            ->assertJsonPath('devices.0.name', 'iPhone 15 Pro')
            ->assertJsonCount(2, 'activity')
            ->assertJsonPath('activity.0.label', 'Signed in on a new device')
            ->assertJsonPath('activity.0.warning', true)
            ->assertJsonPath('activity.1.label', 'Signed in');
    }

    public function test_sign_out_other_devices_keeps_this_session(): void
    {
        $user = $this->customer();
        $mine = $user->createToken('this-phone')->plainTextToken;
        $user->createToken('old-phone');
        $user->createToken('tablet');

        $this->withToken($mine)->postJson('/api/security/sign-out-others')
            ->assertOk()
            ->assertJsonPath('revoked', 2);

        $this->assertSame(1, $user->tokens()->count());
        $this->assertTrue(UserNotification::where('user_id', $user->id)->where('type', 'security')->exists());

        // Still signed in here.
        $this->withToken($mine)->getJson('/api/security')->assertOk()->assertJsonPath('active_sessions', 1);
    }
}
