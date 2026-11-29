<?php

namespace Tests\Feature;

use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\SavingsFunding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SavingsFundingTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '1001234567';
    private const CORPORATE = '1000000001';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.access_token' => 'test-token',
            'vfd.corporate_account' => self::CORPORATE,
        ]);
    }

    private function customer(float $balance = 50000): User
    {
        return User::forceCreate([
            'username' => 'sav' . random_int(1000, 9999),
            'email' => 'sav' . random_int(1000, 9999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 1,
            'vfd_account_number' => self::CUSTOMER,
            'ngn_balance' => $balance,
        ])->fresh();
    }

    /** @param array<int, string> $tsq transactionStatus answers for status checks, in order */
    private function fakeVfd(string $transferStatus, array $tsq = [], string $customerVfdBalance = '50000.00'): void
    {
        $sequence = Http::sequence();
        foreach ($tsq as $status) {
            $sequence->push(['status' => '00', 'data' => ['transactionStatus' => $status]]);
        }

        Http::fake([
            'https://vfd.test/wallet/account/enquiry*' => function ($request) use ($customerVfdBalance) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $isCustomer = ($q['accountNumber'] ?? '') === self::CUSTOMER;

                return Http::response(['status' => '00', 'data' => [
                    'accountNo' => $q['accountNumber'] ?? '',
                    'accountBalance' => $isCustomer ? $customerVfdBalance : '0.00',
                    'accountId' => $isCustomer ? '11' : '22',
                    'client' => $isCustomer ? 'ADA OBI' : 'SECUREVEST LIMITED',
                    'clientId' => $isCustomer ? '1' : '2',
                ]]);
            },
            'https://vfd.test/wallet/transfer' => Http::response([
                'status' => $transferStatus,
                'message' => 'test',
                'data' => ['txnId' => 'VFDTX1', 'sessionId' => 'SESSION1'],
            ]),
            'https://vfd.test/wallet/transactions*' => $sequence,
        ]);
    }

    private function createFixed(User $user, float $amount = 10000): SavingsMovement
    {
        return app(SavingsFunding::class)->start($user, 'create_fixed', $amount, [
            'title' => 'Rent',
            'interest_rate' => 15,
            'interest_disabled' => false,
            'tenure_days' => 30,
            'auto_renew' => false,
        ], null, 'Fixed savings: Rent');
    }

    public function test_with_vfd_switched_off_the_plan_is_created_straight_away(): void
    {
        config(['vfd.enabled' => false]);
        Http::fake();
        $user = $this->customer();

        $movement = $this->createFixed($user);

        $this->assertSame(SavingsMovement::COMPLETED, $movement->status);
        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame('10000.00', (string) SavingsPlan::firstOrFail()->saved_amount);
        Http::assertNothingSent();
    }

    public function test_money_moves_to_the_corporate_account_then_the_plan_is_created(): void
    {
        $this->fakeVfd('00');
        $user = $this->customer();

        $movement = $this->createFixed($user);

        $this->assertSame(SavingsMovement::COMPLETED, $movement->status);
        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);

        $transfer = VfdTransfer::where('reference', $movement->reference)->firstOrFail();
        $this->assertSame(VfdTransfer::SUCCESSFUL, $transfer->status);
        $this->assertSame(VfdTransfer::DEBIT_TO_POOL, $transfer->direction);
        $this->assertSame(self::CORPORATE, $transfer->to_account);
        $this->assertSame(1, SavingsPlan::count());
    }

    public function test_a_vfd_shortfall_is_refused_before_anything_is_recorded(): void
    {
        // Wallet says ₦50,000 but VFD only holds ₦5,000.
        $this->fakeVfd('00', [], '5000.00');
        $user = $this->customer();

        try {
            $this->createFixed($user);
            $this->fail('A shortfall at VFD should be refused.');
        } catch (ValidationException $e) {
            $this->assertSame('Insufficient balance in your account.', collect($e->errors())->flatten()->first());
        }

        $this->assertSame('50000.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame(0, Transaction::where('user_id', $user->id)->count());
        $this->assertSame(0, SavingsMovement::count());
        $this->assertSame(0, VfdTransfer::count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/transfer'));
    }

    public function test_when_vfd_refuses_the_money_goes_back_to_the_wallet(): void
    {
        $this->fakeVfd('51'); // No Sufficient Funds: a definite failure
        $user = $this->customer();

        $movement = $this->createFixed($user);

        $this->assertSame(SavingsMovement::REVERSED, $movement->status);
        $this->assertSame('50000.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame(0, SavingsPlan::count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
    }

    public function test_a_pending_transfer_is_finished_by_the_settlement_job(): void
    {
        // 09 = in progress; the quick re-check still says 09, the settlement job then gets 00.
        $this->fakeVfd('09', ['09', '00']);
        $user = $this->customer();

        $movement = $this->createFixed($user);

        $this->assertSame(SavingsMovement::RESERVED, $movement->status);
        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance); // reserved, can't be spent twice
        $this->assertSame(0, SavingsPlan::count());

        $this->artisan('vfd:settle-pending', ['--min-age' => 0]);

        $this->assertSame(SavingsMovement::COMPLETED, $movement->fresh()->status);
        $this->assertSame(1, SavingsPlan::count());
        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_a_fixed_plan_cannot_be_topped_up_and_nothing_is_charged(): void
    {
        config(['vfd.enabled' => false]);
        $user = $this->customer();
        $this->createFixed($user);
        $plan = SavingsPlan::firstOrFail();

        try {
            app(SavingsFunding::class)->start($user, 'top_up', 5000, [], $plan->id, 'Top-up: Rent');
            $this->fail('A Fixed plan top-up should be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('plan', $e->errors());
        }

        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_insufficient_balance_is_refused(): void
    {
        config(['vfd.enabled' => false]);
        $user = $this->customer(5000);

        $this->expectException(ValidationException::class);
        $this->createFixed($user, 10000);
    }
}