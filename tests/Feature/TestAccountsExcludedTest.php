<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PoolCheckService;
use App\Services\ReconciliationService;
use App\Services\TesterService;
use App\Support\TestAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TestAccountsExcludedTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, string $username, string $account, float $usd, bool $tester): User
    {
        if ($tester) {
            app(TesterService::class)->add($email);
        }

        $user = User::create([
            'first_name' => 'T', 'last_name' => 'U', 'username' => $username,
            'email' => $email, 'password' => 'Password123!',
        ]);

        $user->forceFill(['vfd_account_number' => $account, 'usd_balance' => $usd, 'ngn_balance' => 1000])->save();

        return $user->fresh();
    }

    public function test_test_accounts_include_closed_ones(): void
    {
        config(['vfd.enabled' => false]);
        $tester = $this->user('t@example.com', 't1', '9900000001', 100, true);
        $real = $this->user('r@example.com', 'r1', '1012345678', 10, false);

        $this->assertSame([$tester->id], TestAccounts::ids()->pluck('id')->all());

        app(TesterService::class)->endTesting('Going live with VFD');

        $this->assertSame([$tester->id], TestAccounts::ids()->pluck('id')->all());
        $this->assertNotContains($real->id, TestAccounts::ids()->pluck('id')->all());
    }

    public function test_the_corporate_account_check_ignores_test_dollars(): void
    {
        config(['vfd.enabled' => false]);
        $this->user('t@example.com', 't1', '9900000001', 100, true);
        $this->user('r@example.com', 'r1', '1012345678', 10, false);

        $check = app(PoolCheckService::class)->run(false);

        $this->assertSame('10.00', number_format((float) $check->usd_owed, 2, '.', ''));
    }

    public function test_reconciliation_never_checks_test_accounts(): void
    {
        config(['vfd.enabled' => false]);
        $this->user('t@example.com', 't1', '9900000001', 0, true);
        $real = $this->user('r@example.com', 'r1', '1012345678', 0, false);

        $method = new \ReflectionMethod(ReconciliationService::class, 'customers');
        $method->setAccessible(true);
        $ids = $method->invoke(app(ReconciliationService::class), 'all')->pluck('id')->all();

        $this->assertSame([$real->id], $ids);
    }
}
