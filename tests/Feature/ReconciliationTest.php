<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\PoolCheck;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\SavingsMovement;
use App\Models\User;
use App\Models\WalletFreeze;
use App\Services\PoolCheckService;
use App\Services\ReconciliationService;
use App\Services\Vfd\VfdClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'vfd.enabled' => true,
            'vfd.corporate_account' => '1000000001',
            'vfd.alert_email' => 'alerts@securevest.test',
            'wallet_guard.auto_freeze' => true,
            'wallet_guard.freeze_threshold' => 1,
        ]);
        Mail::fake();
    }

    private function customer(string $account, float $wallet, array $attrs = []): User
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

        $user->forceFill($attrs + ['status' => 'active', 'tier' => 1, 'vfd_account_number' => $account, 'ngn_balance' => $wallet])->save();

        return $user->fresh();
    }

    /** VFD balances by account number. */
    private function vfdBalances(array $balances): void
    {
        $vfd = Mockery::mock(VfdClient::class);
        $vfd->shouldReceive('accountEnquiry')->andReturnUsing(fn ($account) => array_key_exists($account, $balances)
            ? ['success' => true, 'account_balance' => $balances[$account]]
            : ['success' => false, 'message' => 'Timeout']);

        $this->app->instance(VfdClient::class, $vfd);
    }

    private function admin(string $role): Admin
    {
        $admin = Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ]);
        $admin->forceFill(['is_active' => true])->save();

        return $admin->fresh();
    }

    private function runAll(string $trigger = 'schedule', string $scope = ReconciliationRun::SCOPE_ALL): ReconciliationRun
    {
        $service = app(ReconciliationService::class)->withoutPause();

        return $service->run($service->start($trigger, null, $scope));
    }

    public function test_a_run_sorts_customers_and_freezes_a_wallet_higher_than_vfd(): void
    {
        $this->customer('2000000001', 5000);                   // matches
        $over = $this->customer('2000000002', 5000);           // VFD has 4,000: wallet higher -> frozen
        $under = $this->customer('2000000005', 5000);          // VFD has 7,000: VFD higher -> recorded only
        $moving = $this->customer('2000000003', 5000);         // VFD has 6,000 but a savings move is in flight
        $this->customer('2000000004', 5000);                   // VFD does not answer

        SavingsMovement::create([
            'user_id' => $moving->id, 'reference' => 'SAVM-TEST-1', 'direction' => 'in', 'operation' => 'create',
            'amount' => 1000, 'narration' => 'Test', 'status' => SavingsMovement::RESERVED,
        ]);

        $this->vfdBalances([
            '2000000001' => 5000, '2000000002' => 4000, '2000000005' => 7000, '2000000003' => 6000, '1000000001' => 900000,
        ]);

        $run = $this->runAll();

        $this->assertSame(ReconciliationRun::COMPLETED, $run->status);
        $this->assertSame(5, $run->customers_checked);
        $this->assertSame(1, $run->matched);
        $this->assertSame(2, $run->differences);
        $this->assertSame(1, $run->in_progress);
        $this->assertSame(1, $run->unreachable);
        $this->assertSame(1, $run->wallets_frozen);
        $this->assertSame('900000.00', (string) $run->corporate_balance);

        $this->assertNotNull($over->fresh()->wallet_frozen_at);
        $this->assertNull($under->fresh()->wallet_frozen_at);
        $this->assertNull($moving->fresh()->wallet_frozen_at);
        $this->assertTrue(ReconciliationItem::where('user_id', $over->id)->firstOrFail()->froze_wallet);

        Mail::assertSentCount(1);
    }

    public function test_the_same_difference_is_not_emailed_every_half_hour(): void
    {
        $this->admin('finance');
        $this->customer('2000000005', 5000);
        $this->vfdBalances(['2000000005' => 7000]);

        $this->runAll('schedule', ReconciliationRun::SCOPE_ALL);  // nightly: new difference -> email
        $second = $this->runAll('schedule', ReconciliationRun::SCOPE_ALL); // nightly summary only

        $item = ReconciliationItem::where('reconciliation_run_id', $second->id)->firstOrFail();
        $this->assertFalse($item->is_new);
        Mail::assertSentCount(2); // two nightly summaries, the difference listed only in the first
    }

    public function test_a_customer_who_matches_again_has_old_items_closed(): void
    {
        $user = $this->customer('2000000005', 5000);
        $this->vfdBalances(['2000000005' => 7000]);
        $this->runAll('admin');

        $this->vfdBalances(['2000000005' => 5000]);
        $this->runAll('admin');

        $this->assertSame(0, ReconciliationItem::where('user_id', $user->id)->where('status', 'open')->count());
    }

    public function test_a_frozen_wallet_cannot_move_money_and_compliance_lifts_it(): void
    {
        $user = $this->customer('2000000002', 5000);
        $this->vfdBalances(['2000000002' => 4000]);
        $this->runAll('admin');
        $this->assertNotNull($user->fresh()->wallet_frozen_at);

        $response = (new \App\Http\Middleware\EnsureWalletNotFrozen())->handle(
            tap(\Illuminate\Http\Request::create('/api/transfer/send', 'POST'), fn ($r) => $r->setUserResolver(fn () => $user->fresh())),
            fn () => response()->json(['ok' => true]),
        );
        $this->assertSame(423, $response->getStatusCode());

        Sanctum::actingAs($this->admin('finance'));
        $this->getJson("/api/admin/users/{$user->id}/wallet-freeze")->assertOk()->assertJsonPath('frozen', true);
        $this->postJson("/api/admin/users/{$user->id}/unfreeze-wallet", ['reason' => 'VFD reversed a deposit; fixed'])->assertStatus(403);

        Sanctum::actingAs($this->admin('compliance'));
        $this->postJson("/api/admin/users/{$user->id}/unfreeze-wallet", ['reason' => 'short'])->assertStatus(422);
        $this->postJson("/api/admin/users/{$user->id}/unfreeze-wallet", ['reason' => 'VFD reversed a deposit; wallet corrected'])->assertOk();

        $this->assertNull($user->fresh()->wallet_frozen_at);
        $this->assertNotNull(WalletFreeze::firstOrFail()->unfrozen_at);
    }

    public function test_the_30_minute_check_only_covers_recently_active_customers(): void
    {
        $this->customer('2000000001', 5000, ['last_login_at' => now()->subHour()]);
        $this->customer('2000000002', 5000, ['last_login_at' => now()->subDays(10)]);
        $this->vfdBalances(['2000000001' => 5000, '2000000002' => 5000]);

        $run = $this->runAll('schedule', ReconciliationRun::SCOPE_ACTIVE);

        $this->assertSame(1, $run->customers_checked);
        Mail::assertNothingSent(); // all clear, and not the nightly run
    }

    public function test_a_run_is_skipped_while_vfd_is_switched_off(): void
    {
        config(['vfd.enabled' => false]);

        $service = app(ReconciliationService::class);
        $run = $service->run($service->start('admin'));

        $this->assertSame(ReconciliationRun::SKIPPED, $run->status);
    }

    public function test_the_corporate_account_check_flags_a_shortfall(): void
    {
        $this->admin('super_admin');
        $this->customer('2000000001', 0, ['usd_balance' => 100]);
        $this->vfdBalances(['1000000001' => 50000]);

        $check = app(PoolCheckService::class)->run();

        // $100 at the ₦1,600 sell rate = ₦160,000 owed; the corporate account has ₦50,000.
        $this->assertSame(PoolCheck::SHORT, $check->status);
        $this->assertSame('160000.00', (string) $check->total_owed);
        $this->assertSame('-110000.00', (string) $check->cover);
        $this->assertNotNull($check->emailed_at);
    }

    public function test_finance_starts_a_run_and_resolves_a_difference_with_notes(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->admin('finance'));

        $this->postJson('/api/admin/reconciliation/runs')->assertStatus(202);
        $this->postJson('/api/admin/reconciliation/runs')->assertStatus(422); // one at a time

        $user = $this->customer('2000000009', 100);
        $run = ReconciliationRun::firstOrFail();
        $item = ReconciliationItem::create([
            'reconciliation_run_id' => $run->id, 'user_id' => $user->id, 'vfd_account_number' => '2000000009',
            'wallet_balance' => 100, 'vfd_balance' => 50, 'difference' => -50, 'outcome' => ReconciliationItem::DIFFERENCE,
        ]);

        $this->postJson("/api/admin/reconciliation/items/{$item->id}/resolve", ['notes' => 'short'])->assertStatus(422);
        $this->postJson("/api/admin/reconciliation/items/{$item->id}/resolve", ['notes' => 'VFD reversed a deposit; wallet corrected'])->assertOk();

        $this->assertSame('resolved', $item->fresh()->status);
        $this->getJson('/api/admin/reconciliation/runs')->assertOk()->assertJsonStructure(['pool', 'pool_history', 'frozen_wallets']);
    }

    public function test_support_cannot_see_reconciliation(): void
    {
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/reconciliation/runs')->assertStatus(403);
    }
}
