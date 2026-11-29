<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\TransferOrder;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VfdTransferTest extends TestCase
{
    use RefreshDatabase;

    private const SENDER = '1001234567';
    private const RECIPIENT = '1009999999';
    private const CORPORATE = '1000000001';
    private const GTBANK = ['code' => '000013', 'name' => 'GTBank'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.access_token' => 'test-token',
            'vfd.corporate_account' => self::CORPORATE,
            'transfers.vfd_charge' => 10,
            'transfers.stamp_duty' => 50,
            'transfers.stamp_duty_threshold' => 10000,
            'transfers.securevest_fee' => 5,
        ]);
    }

    private function customer(string $account, float $balance, int $tier = 3): User
    {
        return User::forceCreate([
            'username' => 'tr' . random_int(10000, 99999),
            'email' => 'tr' . random_int(10000, 99999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => $tier,
            'vfd_account_number' => $account,
            'ngn_balance' => $balance,
        ])->fresh();
    }

    private function fakeVfd(string $transferStatus = '00', string $senderVfdBalance = '100000.00'): void
    {
        Http::fake([
            'https://vfd.test/wallet/account/enquiry*' => function ($request) use ($senderVfdBalance) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $account = $q['accountNumber'] ?? '';

                return Http::response(['status' => '00', 'data' => [
                    'accountNo' => $account,
                    'accountBalance' => $account === self::SENDER ? $senderVfdBalance : '0.00',
                    'accountId' => substr($account, -3),
                    'client' => 'TEST CLIENT',
                    'clientId' => substr($account, -4),
                ]]);
            },
            'https://vfd.test/wallet/transfer' => Http::response([
                'status' => $transferStatus,
                'message' => 'test',
                'data' => ['txnId' => 'VFDTX', 'sessionId' => 'SESSION'],
            ]),
            'https://vfd.test/wallet/transactions*' => Http::response(['status' => '00', 'data' => ['transactionStatus' => '00']]),
        ]);
    }

    public function test_fees_follow_the_schedule(): void
    {
        $fees = app(TransferService::class);

        $this->assertSame(1015.0, $fees->fees(1000)['total']);
        $this->assertSame(10065.0, $fees->fees(10000)['total']);
        $this->assertSame(0.0, $fees->fees(9999.99)['stamp_duty']);
    }

    public function test_a_bank_transfer_debits_amount_plus_charges_and_sweeps_the_charges(): void
    {
        $this->fakeVfd('00');
        $user = $this->customer(self::SENDER, 20000);

        $order = app(TransferService::class)->sendToBank($user, self::GTBANK, '0123456789', 'ADA OBI', 10000);

        $this->assertSame(TransferOrder::SUCCESSFUL, $order->status);
        $this->assertSame('9935.00', (string) $user->fresh()->ngn_balance); // 20,000 − 10,065
        $this->assertSame('65.00', (string) $order->fee_total);
        $this->assertSame(TransferOrder::FEE_SWEPT, $order->fee_status);

        $this->assertSame(1, VfdTransfer::where('direction', VfdTransfer::USER_TO_BANK)->where('amount', 10000)->count());
        $this->assertSame(1, VfdTransfer::where('direction', VfdTransfer::DEBIT_TO_POOL)->where('amount', 65)->count());
    }

    public function test_when_the_bank_refuses_everything_is_returned(): void
    {
        $this->fakeVfd('51');
        $user = $this->customer(self::SENDER, 20000);

        $order = app(TransferService::class)->sendToBank($user, self::GTBANK, '0123456789', 'ADA OBI', 1000);

        $this->assertSame(TransferOrder::FAILED, $order->status);
        $this->assertSame('20000.00', (string) $user->fresh()->ngn_balance);
        $this->assertNotNull($order->reversal_transaction_id);
        $this->assertSame(0, VfdTransfer::where('direction', VfdTransfer::DEBIT_TO_POOL)->count());
    }

    public function test_the_daily_limit_counts_charges(): void
    {
        $this->fakeVfd('00');
        $user = $this->customer(self::SENDER, 60000, tier: 1); // Tier 1: ₦50,000 a day

        try {
            // ₦49,990 + ₦65 charges = ₦50,055: over the limit.
            app(TransferService::class)->sendToBank($user, self::GTBANK, '0123456789', 'ADA OBI', 49990);
            $this->fail('Should be over the daily limit.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame('60000.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame(0, TransferOrder::count());
    }

    public function test_a_vfd_shortfall_is_refused_before_anything_is_recorded(): void
    {
        $this->fakeVfd('00', '500.00');
        $user = $this->customer(self::SENDER, 20000);

        $this->expectException(ValidationException::class);

        try {
            app(TransferService::class)->sendToBank($user, self::GTBANK, '0123456789', 'ADA OBI', 1000);
        } finally {
            $this->assertSame(0, Transaction::count());
            $this->assertSame(0, TransferOrder::count());
        }
    }

    public function test_an_in_app_transfer_is_free_and_credits_the_recipient(): void
    {
        $this->fakeVfd('00');
        $sender = $this->customer(self::SENDER, 20000);
        $recipient = $this->customer(self::RECIPIENT, 0);

        $order = app(TransferService::class)->sendToUser($sender, $recipient, 5000);

        $this->assertSame(TransferOrder::SUCCESSFUL, $order->status);
        $this->assertSame('0.00', (string) $order->fee_total);
        $this->assertSame('15000.00', (string) $sender->fresh()->ngn_balance);
        $this->assertSame('5000.00', (string) $recipient->fresh()->ngn_balance);
        $this->assertSame(1, VfdTransfer::where('direction', VfdTransfer::USER_TO_USER)->count());
    }
}