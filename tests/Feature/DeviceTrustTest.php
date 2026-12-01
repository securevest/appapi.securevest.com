<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Device;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A new phone on a verified account can look but not move money until the
 * customer passes a selfie check on it.
 */
class DeviceTrustTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.kyc_url' => 'https://vfd-kyc.test',
            'vfd.access_token' => 'test-token',
        ]);

        Cache::flush();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    /** @return array{0: User, 1: string} the customer and a token for the given phone */
    private function customerOn(string $deviceId, bool $trusted, int $tier = 1): array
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

        $user->forceFill([
            'status' => 'active',
            'tier' => $tier,
            'bvn' => '22222222222',
            'bvn_verified_at' => $tier >= 1 ? now() : null,
        ])->save();

        Device::create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'platform' => 'ios',
            'device_model' => 'iPhone16,1',
            'is_trusted' => $trusted,
            'last_used_at' => now(),
        ]);

        return [$user->fresh(), $user->createToken($deviceId)->plainTextToken];
    }

    private function selfie(): string
    {
        $image = imagecreatetruecolor(600, 800);
        ob_start();
        imagejpeg($image, null, 80);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return 'data:image/jpeg;base64,' . base64_encode($bytes);
    }

    public function test_a_new_phone_cannot_move_money_or_change_the_pin(): void
    {
        [, $token] = $this->customerOn('phone-b', trusted: false);

        $this->withToken($token)->postJson('/api/account/pin/change', ['code' => '123456', 'new_pin' => '2468'])
            ->assertStatus(423)
            ->assertJsonPath('code', 'device_verification_required');

        $this->withToken($token)->getJson('/api/device/status')
            ->assertOk()
            ->assertJsonPath('verification_required', true)
            ->assertJsonPath('device', 'iPhone 15 Pro');
    }

    public function test_a_trusted_phone_and_a_tier_0_account_are_not_stopped(): void
    {
        [, $trusted] = $this->customerOn('phone-a', trusted: true);
        $this->withToken($trusted)->postJson('/api/account/pin/change', [])->assertStatus(422);

        [, $tier0] = $this->customerOn('phone-c', trusted: false, tier: 0);
        $this->withToken($tier0)->postJson('/api/account/pin/change', [])->assertStatus(422);
    }

    public function test_a_matching_selfie_confirms_the_phone(): void
    {
        [$user, $token] = $this->customerOn('phone-b', trusted: false);

        Http::fake([
            'vfd.test/wallet/checkliveness' => Http::response(['status' => '00', 'data' => ['probability' => 0.93, 'quality' => 0.8]]),
            'vfd-kyc.test/image/match' => Http::response(['status' => '00', 'data' => ['isMatch' => true, 'similarityScore' => 91.5]]),
        ]);

        $this->withToken($token)->postJson('/api/device/verify-selfie', ['selfie' => $this->selfie()])
            ->assertOk()
            ->assertJsonPath('verification_required', false);

        $this->assertTrue(Device::where('device_id', 'phone-b')->first()->is_trusted);
        $this->assertTrue(UserNotification::where('user_id', $user->id)->where('title', 'New device confirmed')->exists());

        // Money and PIN changes are allowed again (now only validation stops this empty request).
        $this->withToken($token)->postJson('/api/account/pin/change', [])->assertStatus(422);
    }

    public function test_a_selfie_that_does_not_match_keeps_the_phone_blocked(): void
    {
        [, $token] = $this->customerOn('phone-b', trusted: false);

        Http::fake([
            'vfd.test/wallet/checkliveness' => Http::response(['status' => '00', 'data' => ['probability' => 0.93]]),
            'vfd-kyc.test/image/match' => Http::response(['status' => '00', 'data' => ['isMatch' => false, 'similarityScore' => 12.0]]),
        ]);

        $this->withToken($token)->postJson('/api/device/verify-selfie', ['selfie' => $this->selfie()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('selfie');

        $this->assertFalse(Device::where('device_id', 'phone-b')->first()->is_trusted);
    }

    public function test_while_vfd_is_off_the_phone_stays_view_only(): void
    {
        [, $token] = $this->customerOn('phone-b', trusted: false);
        config(['vfd.enabled' => false]);

        $this->withToken($token)->getJson('/api/device/status')->assertOk()->assertJsonPath('check_available', false);
        $this->withToken($token)->postJson('/api/device/verify-selfie', ['selfie' => $this->selfie()])->assertStatus(503);
    }
}
