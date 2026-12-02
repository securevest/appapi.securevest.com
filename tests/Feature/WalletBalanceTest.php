<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet2',
            'vfd.access_token' => 'test-token',
        ]);

        $aliases = app('router')->getMiddleware();

        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            ThrottleRequests::class,
        ]));
    }

    private function customer(string $wallet = '1000.00', ?string $account = '1000000001'): array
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
            'tier' => 1,
            'ngn_balance' => $wallet,
            'vfd_account_number' => $account,
        ])->save();

        return [$user->fresh(), $user->createToken('device-' . $suffix)->plainTextToken];
    }

    private function vfdBalance(string $balance): void
    {
        Http::fake(['*/account/enquiry*' => Http::response([
            'status' => '00',
            'data' => [
                'accountNo' => '1000000001',
                'accountBalance' => $balance,
                'accountId' => '55',
                'clientId' => '77',
                'client' => 'Ada Okafor',
            ],
        ])]);
    }

    public function test_balance_comes_live_from_vfd_and_is_cached(): void
    {
        [, $token] = $this->customer('1000.00');
        $this->vfdBalance('1250.50');

        $this->withToken($token)->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJson(['ngn_balance' => 1250.5, 'source' => 'vfd', 'vfd_balance' => 1250.5, 'wallet_balance' => 1000, 'pending' => false]);

        $this->withToken($token)->getJson('/api/wallet/balance')->assertOk()->assertJson(['ngn_balance' => 1250.5]);

        Http::assertSentCount(1);
    }

    public function test_falls_back_to_the_wallet_when_vfd_fails(): void
    {
        [, $token] = $this->customer('1000.00');
        Http::fake(['*/account/enquiry*' => Http::response(['status' => '99', 'message' => 'down'], 500)]);

        $this->withToken($token)->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJson(['ngn_balance' => 1000, 'source' => 'wallet', 'vfd_balance' => null]);

        $this->assertNull(Cache::get('vfd_balance:' . User::first()->id));
    }

    public function test_shows_the_wallet_while_a_payment_waits_for_the_bank(): void
    {
        [, $token] = $this->customer('700.00');
        $this->vfdBalance('1000.00');

        $this->partialMock(ReconciliationService::class, function ($mock) {
            $mock->shouldReceive('inFlight')->andReturn(['transfers' => 1]);
        });

        $this->withToken($token)->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJson(['ngn_balance' => 700, 'source' => 'wallet', 'pending' => true]);

        Http::assertNothingSent();
    }

    public function test_uses_the_wallet_when_vfd_is_switched_off(): void
    {
        config(['vfd.enabled' => false]);
        [, $token] = $this->customer('500.00');
        Http::fake();

        $this->withToken($token)->getJson('/api/wallet/balance')
            ->assertOk()
            ->assertJson(['ngn_balance' => 500, 'source' => 'wallet']);

        Http::assertNothingSent();
    }

    public function test_a_payment_makes_the_next_read_ask_vfd_again(): void
    {
        [$user, $token] = $this->customer('1000.00');
        $this->vfdBalance('1000.00');

        $this->withToken($token)->getJson('/api/wallet/balance')->assertOk()->assertJson(['ngn_balance' => 1000]);

        // A payment settles: our wallet changes, so the cached VFD figure is not reused.
        $user->forceFill(['ngn_balance' => '400.00'])->save();

        $this->withToken($token)->getJson('/api/wallet/balance')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_needs_sign_in(): void
    {
        $this->getJson('/api/wallet/balance')->assertUnauthorized();
    }
}
