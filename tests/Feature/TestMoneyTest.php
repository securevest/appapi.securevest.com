<?php

namespace Tests\Feature;

use App\Exceptions\VfdNotSentException;
use App\Models\Admin;
use App\Models\User;
use App\Services\TesterService;
use App\Services\TestMoney;
use App\Services\TransactionHashService;
use App\Services\Vfd\VfdMoveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TestMoneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['vfd.enabled' => false]);
        Http::fake();
    }

    private function user(string $email, string $username, bool $tester, string $account): User
    {
        if ($tester) {
            app(TesterService::class)->add($email);
        }

        $user = User::create([
            'first_name' => 'Test', 'last_name' => 'User', 'username' => $username,
            'email' => $email, 'password' => 'Password123!',
        ]);

        $user->forceFill(['vfd_account_number' => $account, 'status' => 'active'])->save();

        return $user->fresh();
    }

    public function test_test_money_is_credited_and_the_ledger_chain_holds(): void
    {
        $user = $this->user('t@example.com', 't1', true, '9900000001');

        $balance = app(TestMoney::class)->credit($user, 5000, 'NGN');
        app(TestMoney::class)->credit($user, 2500.50, 'NGN');

        $this->assertSame('5000.00', $balance);
        $this->assertSame('7500.50', (string) $user->fresh()->ngn_balance);
        $this->assertSame([], app(TransactionHashService::class)->verifyChainForUser($user->id));
    }

    public function test_a_test_account_moves_money_without_touching_vfd(): void
    {
        $user = $this->user('t@example.com', 't1', true, '9900000001');

        $transfer = app(VfdMoveService::class)->debitToPool($user, 1000, 'TESTREF-0001', 'savings_funding', 'Test saving');

        $this->assertSame('successful', $transfer->status);
        $this->assertStringStartsWith('TEST-', (string) $transfer->vfd_reference);
        Http::assertNothingSent();
    }

    public function test_a_test_account_cannot_send_to_a_real_customer(): void
    {
        $tester = $this->user('t@example.com', 't1', true, '9900000001');
        $real = $this->user('r@example.com', 'r1', false, '1012345678');

        $transfer = app(VfdMoveService::class)->sendToUser($tester, $real, 500, 'TESTREF-0002', 'Test');

        $this->assertSame('failed', $transfer->status);
        Http::assertNothingSent();
    }

    public function test_a_test_account_can_send_to_another_test_account(): void
    {
        $a = $this->user('a@example.com', 'a1', true, '9900000001');
        $b = $this->user('b@example.com', 'b1', true, '9900000002');

        $transfer = app(VfdMoveService::class)->sendToUser($a, $b, 500, 'TESTREF-0003', 'Test');

        $this->assertSame('successful', $transfer->status);
    }

    public function test_a_real_customer_still_cannot_move_money_while_vfd_is_off(): void
    {
        $real = $this->user('r@example.com', 'r1', false, '1012345678');

        $this->expectException(VfdNotSentException::class);

        app(VfdMoveService::class)->debitToPool($real, 1000, 'TESTREF-0004', 'savings_funding', 'Real');
    }
}
