<?php

namespace Tests\Feature;

use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\SavingsFunding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SavingsWithdrawalTest extends TestCase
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

    private function customer(): User
    {
        return User::forceCreate([
            'username' => 'wd' . random_int(1000, 9999),
            'email' => 'wd' . random_int(1000, 9999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 1,
            'vfd_account_number' => self::CUSTOMER,
            'ngn_balance' => 0,
        ])->fresh();
    }

    /** Flexi plan: ₦10,000 saved, of which ₦1,000 is interest. */
    private function flexi(User $user): SavingsPlan
    {
        return SavingsPlan::forceCreate([
            'user_id' => $user->id,
            'type' => 'flexi',
            'title' => 'Rainy day',
            'currency' => 'NGN',
            'saved_amount' => 10000,
            'interest_earned' => 1000,
            'interest_rate' => 15,
            'interest_disabled' => false,
            'auto_debit' => false,
            'status' => 'active',
        ])->fresh();
    }

    private function fakeVfd(string $transferStatus, array $tsq = [], string $corporateBalance = '1000000.00'): void
    {
        $sequence = Http::sequence();
        foreach ($tsq as $status) {
            $sequence->push(['status' => '00', 'data' => ['transactionStatus' => $status]]);
        }

        Http::fake([
            'https://vfd.test/wallet/account/enquiry*' => function ($request) use ($corporateBalance) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $isCustomer = ($q['accountNumber'] ?? '') === self::CUSTOMER;

                return Http::response(['status' => '00', 'data' => [
                    'accountNo' => $q['accountNumber'] ?? '',
                    'accountBalance' => $isCustomer ? '0.00' : $corporateBalance,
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

    public function test_with_vfd_switched_off_the_wallet_is_credited_straight_away(): void
    {
        config(['vfd.enabled' => false]);
        Http::fake();
        $user = $this->customer();
        $plan = $this->flexi($user);

        $movement = app(SavingsFunding::class)->withdraw($user, $plan->id);

        // ₦10,000 out; 10% tax on the ₦1,000 interest = ₦100.
        $this->assertSame(SavingsMovement::COMPLETED, $movement->status);
        $this->assertSame('9900.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame('withdrawn', $plan->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_the_payout_moves_from_the_corporate_account_then_the_wallet_is_credited(): void
    {
        $this->fakeVfd('00');
        $user = $this->customer();
        $plan = $this->flexi($user);

        $movement = app(SavingsFunding::class)->withdraw($user, $plan->id);

        $this->assertSame(SavingsMovement::COMPLETED, $movement->status);
        $this->assertSame('9900.00', (string) $user->fresh()->ngn_balance);

        $transfer = VfdTransfer::where('reference', $movement->reference)->firstOrFail();
        $this->assertSame(VfdTransfer::CREDIT_FROM_POOL, $transfer->direction);
        $this->assertSame(self::CORPORATE, $transfer->from_account);
        $this->assertSame('9900.00', (string) $transfer->amount);
    }

    public function test_a_low_corporate_balance_is_refused_before_the_plan_changes(): void
    {
        $this->fakeVfd('00', [], '500.00');
        $user = $this->customer();
        $plan = $this->flexi($user);

        try {
            app(SavingsFunding::class)->withdraw($user, $plan->id);
            $this->fail('A payout the corporate account cannot cover should be refused.');
        } catch (ValidationException $e) {
            $this->assertSame('Withdrawals are briefly unavailable. Please try again shortly.', collect($e->errors())->flatten()->first());
        }

        $plan->refresh();
        $this->assertSame('active', $plan->status);
        $this->assertSame('10000.00', (string) $plan->saved_amount);
        $this->assertSame(0, SavingsMovement::count());
        $this->assertSame(0, VfdTransfer::count());
    }

    public function test_when_vfd_refuses_the_plan_is_restored_and_the_wallet_untouched(): void
    {
        $this->fakeVfd('51');
        $user = $this->customer();
        $plan = $this->flexi($user);

        $movement = app(SavingsFunding::class)->withdraw($user, $plan->id);

        $this->assertSame(SavingsMovement::REVERSED, $movement->status);
        $this->assertSame('0.00', (string) $user->fresh()->ngn_balance);

        $plan->refresh();
        $this->assertSame('active', $plan->status);
        $this->assertSame('10000.00', (string) $plan->saved_amount);
        $this->assertSame('1000.00', (string) $plan->interest_earned);
    }

    public function test_a_pending_payout_is_finished_by_the_settlement_job(): void
    {
        $this->fakeVfd('09', ['09', '00']);
        $user = $this->customer();
        $plan = $this->flexi($user);

        $movement = app(SavingsFunding::class)->withdraw($user, $plan->id, 4000);

        $this->assertSame(SavingsMovement::RESERVED, $movement->status);
        $this->assertSame('0.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame('6000.00', (string) $plan->fresh()->saved_amount); // reserved: can't be withdrawn twice

        $this->artisan('vfd:settle-pending', ['--min-age' => 0]);

        // ₦4,000 out, all of it from the ₦1,000 interest first: tax ₦100.
        $this->assertSame(SavingsMovement::COMPLETED, $movement->fresh()->status);
        $this->assertSame('3900.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_a_matured_plan_is_paid_out_through_vfd(): void
    {
        $this->fakeVfd('00');
        $user = $this->customer();

        $plan = SavingsPlan::forceCreate([
            'user_id' => $user->id,
            'type' => 'fixed',
            'title' => 'School fees',
            'currency' => 'NGN',
            'saved_amount' => 10000,
            'principal_amount' => 10000,
            'interest_rate' => 15,
            'interest_disabled' => false,
            'tenure_days' => 30,
            'start_date' => now()->subDays(30)->toDateString(),
            'maturity_date' => now()->toDateString(),
            'auto_renew' => false,
            'is_locked' => true,
            'status' => 'active',
        ]);

        $this->artisan('savings:process-matured-fixed-plans')->assertSuccessful();

        // ₦10,000 × 15% × 30/365 = ₦123.29 interest, less 10% tax = ₦110.96.
        $this->assertSame('10110.96', (string) $user->fresh()->ngn_balance);
        $this->assertSame('matured', $plan->fresh()->status);
        $this->assertSame(1, VfdTransfer::where('direction', VfdTransfer::CREDIT_FROM_POOL)->count());
    }
}