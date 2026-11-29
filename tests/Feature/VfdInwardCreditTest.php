<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Models\VfdInwardCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class VfdInwardCreditTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/webhooks/vfd/inward-credit';
    private const SIGNATURE = 'securevest test-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.access_token' => 'test-token',
            'vfd.corporate_account' => '1000000001',
            'vfd.webhook_secret' => 'test-secret',
            'vfd.webhook_signature_prefix' => 'securevest',
            'vfd.webhook_allowed_ips' => [],
        ]);

        Mail::fake();
    }

    private function customer(): User
    {
        return User::forceCreate([
            'username' => 'dep' . random_int(1000, 9999),
            'email' => 'dep' . random_int(1000, 9999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 1,
            'vfd_account_number' => '1001234567',
            'ngn_balance' => 0,
        ])->fresh();
    }

    private function vfdBalance(string ...$balances): void
    {
        $sequence = Http::sequence();

        foreach ($balances as $balance) {
            $sequence->push(['status' => '00', 'data' => [
                'accountNo' => '1001234567', 'accountBalance' => $balance,
                'accountId' => '42', 'client' => 'ADA OBI', 'clientId' => '7',
            ]]);
        }

        Http::fake(['https://vfd.test/wallet/account/enquiry*' => $sequence]);
    }

    private function notify(array $overrides = [], string $signature = self::SIGNATURE)
    {
        return $this->withHeaders(['X-Signature' => $signature])->postJson(self::URL, $overrides + [
            'reference' => 'VFD-REF-0001',
            'amount' => '5000.00',
            'account_number' => '1001234567',
            'originator_account_number' => '0123456789',
            'originator_account_name' => 'ADA OBI',
            'originator_bank' => '000013',
            'originator_narration' => 'savings',
            'timestamp' => '2026-11-29 18:00:00',
            'session_id' => '000013261129180000123456789012',
        ]);
    }

    public function test_a_genuine_deposit_is_credited_once(): void
    {
        $user = $this->customer();
        $this->vfdBalance('5000.00', '5000.00');

        $this->notify()->assertOk();

        $this->assertSame('5000.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame(VfdInwardCredit::CREDITED, VfdInwardCredit::first()->status);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());

        // VFD resends the same notification: nothing more is credited.
        $this->notify()->assertOk()->assertJsonPath('message', 'Already received.');
        $this->assertSame('5000.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->count());
    }

    public function test_a_bad_signature_is_refused_and_not_stored(): void
    {
        $user = $this->customer();
        Http::fake();

        $this->notify([], 'securevest wrong-secret')->assertStatus(401);

        $this->assertSame(0, VfdInwardCredit::count());
        $this->assertSame('0.00', (string) $user->fresh()->ngn_balance);
        Http::assertNothingSent();
    }

    public function test_money_from_the_corporate_account_is_ignored(): void
    {
        $user = $this->customer();
        Http::fake();

        $this->notify(['originator_account_number' => '1000000001'])->assertOk();

        $this->assertSame(VfdInwardCredit::IGNORED, VfdInwardCredit::first()->status);
        $this->assertSame('0.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_a_deposit_vfd_cannot_confirm_is_held_then_credited_by_the_retry_job(): void
    {
        $user = $this->customer();
        $this->vfdBalance('0.00', '5000.00');

        $this->notify()->assertOk();

        $credit = VfdInwardCredit::first();
        $this->assertSame(VfdInwardCredit::HELD, $credit->status);
        $this->assertSame('0.00', (string) $user->fresh()->ngn_balance);

        $this->artisan('vfd:process-inward-credits')->assertSuccessful();

        $this->assertSame(VfdInwardCredit::CREDITED, $credit->fresh()->status);
        $this->assertSame('5000.00', (string) $user->fresh()->ngn_balance);
    }
}