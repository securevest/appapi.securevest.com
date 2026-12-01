<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceTrusted;
use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\AccountStatusLog;
use App\Models\User;
use App\Models\WalletFreeze;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountClosureTest extends TestCase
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
            EnsureDeviceTrusted::class,
            ThrottleRequests::class,
        ]));

        Mail::fake();
    }

    private function customer(float $ngn = 0): User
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

        $user->forceFill(['status' => 'active', 'tier' => 1, 'ngn_balance' => $ngn, 'usd_balance' => 0])->save();

        return $user->fresh();
    }

    public function test_empty_account_closes_and_is_signed_out(): void
    {
        $user = $this->customer();
        $user->createToken('phone-1');
        Sanctum::actingAs($user);

        $this->getJson('/api/account/close')->assertOk()->assertJsonPath('can_close', true);

        $this->postJson('/api/account/close', ['password' => 'Password12345', 'reason' => 'not_using'])
            ->assertOk();

        $user->refresh();
        $this->assertSame('deactivated', $user->status);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(AccountStatusLog::where('user_id', $user->id)->where('status', 'deactivated')->exists());

        // Nothing is deleted.
        $this->assertNotNull(User::find($user->id));
    }

    public function test_money_left_blocks_closing(): void
    {
        $user = $this->customer(1500);
        Sanctum::actingAs($user);

        $this->getJson('/api/account/close')
            ->assertOk()
            ->assertJsonPath('can_close', false)
            ->assertJsonPath('blockers.0.key', 'ngn_balance');

        $this->postJson('/api/account/close', ['password' => 'Password12345', 'reason' => 'fees'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('account');

        $this->assertSame('active', $user->fresh()->status);
    }

    public function test_wallet_hold_blocks_closing(): void
    {
        $user = $this->customer();
        WalletFreeze::forceCreate([
            'user_id' => $user->id,
            'source' => WalletFreeze::SOURCE_RECONCILIATION,
            'reason' => 'Test',
            'wallet_balance' => 0,
            'vfd_balance' => 0,
            'frozen_at' => now(),
        ]);
        Sanctum::actingAs($user);

        $this->getJson('/api/account/close')->assertJsonPath('can_close', false)->assertJsonFragment(['key' => 'hold']);
    }

    public function test_wrong_password_and_bad_reason_are_refused(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);

        $this->postJson('/api/account/close', ['password' => 'wrong', 'reason' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/account/close', ['password' => 'Password12345', 'reason' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->assertSame('active', $user->fresh()->status);
    }
}
