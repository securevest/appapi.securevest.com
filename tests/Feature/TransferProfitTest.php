<?php

namespace Tests\Feature;

use App\Models\TransferOrder;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransferProfitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // VFD off: the transfer completes at once. Charges from config.
        config([
            'vfd.enabled' => false,
            'transfers.vfd_charge' => 10,
            'transfers.stamp_duty' => 50,
            'transfers.stamp_duty_threshold' => 10000,
            'transfers.securevest_fee' => 15,
        ]);
    }

    private function customer(string $balance = '20000.00'): User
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

        $user->forceFill(['status' => 'active', 'tier' => 1, 'ngn_balance' => $balance])->save();

        return $user->fresh();
    }

    public function test_bank_transfer_profit_is_the_securevest_fee(): void
    {
        $user = $this->customer();

        $service = app(TransferService::class);
        $fees = $service->fees(12000); // whatever finance has set (or the config fallback)

        $order = $service->sendToBank($user, ['code' => '000013', 'name' => 'GTBank'], '0123456789', 'Bola Ade', 12000);

        $this->assertSame(TransferOrder::SUCCESSFUL, $order->status);
        $this->assertSame(number_format($fees['securevest_fee'], 2, '.', ''), (string) $order->profit);
    }

    public function test_transfer_between_customers_has_no_profit(): void
    {
        $sender = $this->customer();
        $recipient = $this->customer('0.00');

        $order = app(TransferService::class)->sendToUser($sender, $recipient, 1000);

        $this->assertSame(TransferOrder::SUCCESSFUL, $order->status);
        $this->assertSame('0.00', (string) $order->profit);
    }

    public function test_failed_transfer_has_no_profit(): void
    {
        $user = $this->customer();
        $service = app(TransferService::class);

        $order = TransferOrder::create([
            'user_id' => $user->id,
            'kind' => 'bank',
            'reference' => 'TRF-' . Str::upper(Str::random(16)),
            'amount' => 1000,
            'securevest_fee' => 15,
            'fee_total' => 25,
            'total' => 1025,
            'status' => TransferOrder::PENDING,
            'fee_status' => TransferOrder::FEE_NOT_NEEDED,
        ]);

        $service->fail($order, 'Refused by the bank');

        $this->assertNull($order->fresh()->profit);
    }
}
