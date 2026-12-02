<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceTrusted;
use App\Http\Middleware\EnsureScreeningCleared;
use App\Http\Middleware\EnsureWalletNotFrozen;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class VisaOnlyCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cards.enabled' => true]);

        $aliases = app('router')->getMiddleware();

        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            $aliases['idempotent'] ?? null,
            EnsureScreeningCleared::class,
            EnsureWalletNotFrozen::class,
            EnsureDeviceTrusted::class,
            ThrottleRequests::class,
        ]));
    }

    public function test_only_visa_cards_can_be_created(): void
    {
        Http::fake();

        $suffix = Str::lower(Str::random(6));
        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);
        $user->forceFill(['status' => 'active', 'tier' => 1, 'bvn_verified_at' => now(), 'card_holder_id' => 'holder-1', 'usd_balance' => 50])->save();

        Device::create([
            'user_id' => $user->id,
            'device_id' => 'device-' . $suffix,
            'platform' => 'ios',
            'device_model' => 'iPhone18,1',
            'is_trusted' => true,
            'last_used_at' => now(),
        ]);

        $token = $user->createToken('device-' . $suffix)->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/cards', ['card_type' => 'MASTERCARD', 'amount' => 5, 'pay_with' => 'USD', 'pin' => '1234'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('card_type');

        Http::assertNothingSent();
    }
}
