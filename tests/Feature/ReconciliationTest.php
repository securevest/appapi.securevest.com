<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\SavingsMovement;
use App\Models\User;
use App\Services\ReconciliationService;
use App\Services\Vfd\VfdClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        config(['vfd.enabled' => true, 'vfd.corporate_account' => '1000000001', 'vfd.alert_email' => null]);
    }

    private function customer(string $account, float $wallet): User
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

        $user->forceFill(['status' => 'active', 'tier' => 1, 'vfd_account_number' => $account, 'ngn_balance' => $wallet])->save();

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
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    public function test_a_run_sorts_customers_into_matched_differences_in_progress_and_unreachable(): void
    {
        $this->customer('2000000001', 5000);              // matches
        $wrong = $this->customer('2000000002', 5000);     // VFD has 4,000: real difference
        $moving = $this->customer('2000000003', 5000);    // VFD has 6,000 but a savings move is in flight
        $this->customer('2000000004', 5000);              // VFD does not answer

        SavingsMovement::create([
            'user_id' => $moving->id, 'reference' => 'SAVM-TEST-1', 'direction' => 'in', 'operation' => 'create',
            'amount' => 1000, 'narration' => 'Test', 'status' => SavingsMovement::RESERVED,
        ]);

        $this->vfdBalances([
            '2000000001' => 5000, '2000000002' => 4000, '2000000003' => 6000, '1000000001' => 900000,
        ]);

        $service = app(ReconciliationService::class)->withoutPause();
        $run = $service->run($service->start('schedule'));

        $this->assertSame(ReconciliationRun::COMPLETED, $run->status);
        $this->assertSame(4, $run->customers_checked);
        $this->assertSame(1, $run->matched);
        $this->assertSame(1, $run->differences);
        $this->assertSame(1, $run->in_progress);
        $this->assertSame(1, $run->unreachable);
        $this->assertSame('900000.00', (string) $run->corporate_balance);

        $item = ReconciliationItem::where('user_id', $wrong->id)->firstOrFail();
        $this->assertSame(ReconciliationItem::DIFFERENCE, $item->outcome);
        $this->assertSame('-1000.00', (string) $item->difference);
    }

    public function test_a_run_is_skipped_while_vfd_is_switched_off(): void
    {
        config(['vfd.enabled' => false]);

        $service = app(ReconciliationService::class);
        $run = $service->run($service->start('schedule'));

        $this->assertSame(ReconciliationRun::SKIPPED, $run->status);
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
    }

    public function test_support_cannot_see_reconciliation(): void
    {
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/reconciliation/runs')->assertStatus(403);
    }
}
