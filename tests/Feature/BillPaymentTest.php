<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\BillPayment;
use App\Models\BillPlan;
use App\Models\BillProvider;
use App\Models\User;
use App\Services\Bills\BillPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * VFD is switched off here, so only the wallet moves.
 * Data plans file: plan 101 (MTN 1GB, cost ₦280) -> ₦300 with the ₦20 markup.
 */
class BillPaymentTest extends TestCase
{
    use RefreshDatabase;

    private string $plansFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->plansFile = storage_path('framework/testing-data-plans-' . Str::random(6) . '.json');
        file_put_contents($this->plansFile, json_encode(['Dataplans' => ['MTN_PLAN' => ['ALL' => [
            ['id' => 101, 'plan' => '1.0GB', 'plan_amount' => '280', 'plan_type' => 'SME', 'month_validate' => '30 days', 'plan_network' => 'MTN'],
            ['id' => 102, 'plan' => '2.0GB', 'plan_amount' => '10000', 'plan_type' => 'SME', 'month_validate' => '30 days', 'plan_network' => 'MTN'],
        ]]]]));

        config([
            'vfd.enabled' => false,
            'bills.data.plans_file' => $this->plansFile,
            'bills.data.markup' => 20,
            'bills.datastation.base_url' => 'https://ds.test/api',
            'bills.datastation.token' => 'ds-token',
            'bills.mostcheapest.base_url' => 'https://mc.test',
            'bills.mostcheapest.key' => 'mc-key',
        ]);

        Cache::flush();

        BillProvider::create(['category' => 'airtime', 'name' => 'MTN', 'code' => 'mtn', 'external_reference' => ['network_id' => 1], 'is_active' => true]);
        BillProvider::create(['category' => 'data', 'name' => 'MTN', 'code' => 'mtn-data', 'external_reference' => ['network' => 'MTN'], 'is_active' => true]);
        BillProvider::create(['category' => 'electricity', 'name' => 'Ikeja Electric', 'code' => 'ikeja', 'external_reference' => ['disco_id' => 1, 'disco_name' => 'ikeja-electric'], 'is_active' => true]);
        $dstv = BillProvider::create(['category' => 'cable', 'name' => 'DSTV', 'code' => 'dstv', 'external_reference' => ['cablename' => 'DSTV'], 'is_active' => true]);
        BillPlan::create(['bill_provider_id' => $dstv->id, 'name' => 'Compact', 'price' => 15700, 'external_reference' => ['cableplan_id' => 7], 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        @unlink($this->plansFile);
        parent::tearDown();
    }

    private function customer(float $balance = 40000): User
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

    private function bills(): BillPaymentService
    {
        return app(BillPaymentService::class);
    }

    public function test_data_is_charged_the_plan_price_not_what_the_app_sends(): void
    {
        Http::fake(['mc.test/api/data/' => Http::response(['Status' => 'successful', 'id' => 555, 'plan_amount' => 280])]);
        $user = $this->customer();

        $bill = $this->bills()->pay($user, ['type' => 'data', 'provider' => 'mtn-data', 'recipient' => '08031234567', 'bundle_id' => 101, 'amount' => 1]);

        $this->assertSame(BillPayment::COMPLETED, $bill->status);
        $this->assertSame('300.00', (string) $bill->amount);
        $this->assertSame('20.00', (string) $bill->profit);
        $this->assertSame('39700.00', (string) $user->fresh()->ngn_balance);

        Http::assertSent(fn ($r) => $r->url() === 'https://mc.test/api/data/' && $r['plan'] === '101' && $r['network'] === 1);
    }

    public function test_a_switched_off_plan_cannot_be_bought(): void
    {
        $this->expectException(ValidationException::class);

        $this->bills()->pay($this->customer(), ['type' => 'data', 'provider' => 'mtn-data', 'recipient' => '08031234567', 'bundle_id' => 102]);
    }

    public function test_airtime_goes_through_datastation(): void
    {
        Http::fake(['ds.test/api/topup/' => Http::response(['Status' => 'successful', 'ident' => 'DS-1', 'paid_amount' => 980])]);
        $user = $this->customer();

        $bill = $this->bills()->pay($user, ['type' => 'airtime', 'provider' => 'mtn', 'recipient' => '08031234567', 'amount' => 1000]);

        $this->assertSame(BillPayment::COMPLETED, $bill->status);
        $this->assertSame('DS-1', $bill->provider_reference);
        $this->assertSame('39000.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_a_refused_bill_gives_the_money_back(): void
    {
        Http::fake(['ds.test/api/topup/' => Http::response(['Status' => 'failed', 'error' => 'Invalid number'], 400)]);
        $user = $this->customer();

        $bill = $this->bills()->pay($user, ['type' => 'airtime', 'provider' => 'mtn', 'recipient' => '08031234567', 'amount' => 1000]);

        $this->assertSame(BillPayment::REVERSED, $bill->status);
        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);
        $this->assertNotNull($bill->reversal_transaction_id);
    }

    public function test_an_unclear_answer_is_held_for_review_not_refunded(): void
    {
        Http::fake(['ds.test/api/topup/' => Http::response('Gateway timeout', 504)]);
        $user = $this->customer();

        $bill = $this->bills()->pay($user, ['type' => 'airtime', 'provider' => 'mtn', 'recipient' => '08031234567', 'amount' => 1000]);

        $this->assertSame(BillPayment::REVIEW, $bill->status);
        $this->assertSame('39000.00', (string) $user->fresh()->ngn_balance); // still taken: an admin decides
    }

    public function test_electricity_checks_the_meter_and_returns_the_token(): void
    {
        Http::fake([
            'mc.test/ajax/validate_meter_number/*' => Http::response(['name' => 'ADA OKAFOR', 'address' => '1 Allen Avenue']),
            'mc.test/api/billpayment/' => Http::response(['Status' => 'successful', 'id' => 9, 'token' => 'Token : 1234-5678-9012', 'paid_amount' => 4950]),
        ]);
        $user = $this->customer();

        $bill = $this->bills()->pay($user, ['type' => 'electricity', 'provider' => 'ikeja', 'recipient' => '45012345678', 'meter_type' => 'prepaid', 'amount' => 5000]);

        $this->assertSame(BillPayment::COMPLETED, $bill->status);
        $this->assertSame('1234-5678-9012', $bill->token);
        $this->assertSame('ADA OKAFOR', $bill->customer_name);
    }

    public function test_cable_uses_the_package_price(): void
    {
        Http::fake([
            'mc.test/ajax/validate_iuc/*' => Http::response(['name' => 'ADA OKAFOR']),
            'mc.test/api/cablesub/' => Http::response(['Status' => 'successful', 'id' => 10]),
        ]);
        $user = $this->customer();
        $plan = BillPlan::firstOrFail();

        $bill = $this->bills()->pay($user, ['type' => 'cable', 'provider' => 'dstv', 'recipient' => '7012345678', 'plan_id' => $plan->id]);

        $this->assertSame(BillPayment::COMPLETED, $bill->status);
        $this->assertSame('15700.00', (string) $bill->amount);
        $this->assertSame('24300.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_the_daily_limit_applies(): void
    {
        config(['kyc.daily_limits' => [0 => 0, 1 => 50000, 2 => 200000, 3 => 1000000]]);
        Http::fake(['mc.test/ajax/validate_meter_number/*' => Http::response(['name' => 'ADA OKAFOR'])]);
        $user = $this->customer(100000);

        try {
            $this->bills()->pay($user, ['type' => 'electricity', 'provider' => 'ikeja', 'recipient' => '45012345678', 'meter_type' => 'prepaid', 'amount' => 60000]);
            $this->fail('The daily limit was not applied.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('daily transaction limit', $e->errors()['amount'][0]);
        }

        $this->assertSame('100000.00', (string) $user->fresh()->ngn_balance);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/billpayment/'));
    }

    public function test_the_same_idempotency_key_never_charges_twice(): void
    {
        Http::fake(['ds.test/api/topup/' => Http::response(['Status' => 'successful', 'ident' => 'DS-2'])]);
        $user = $this->customer();
        $order = ['type' => 'airtime', 'provider' => 'mtn', 'recipient' => '08031234567', 'amount' => 500];

        $first = $this->bills()->pay($user, $order, 'key-1');
        $second = $this->bills()->pay($user->fresh(), $order, 'key-1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame('39500.00', (string) $user->fresh()->ngn_balance);
        Http::assertSentCount(1);
    }

    public function test_finance_resolves_a_review_by_refunding(): void
    {
        Http::fake(['ds.test/api/topup/' => Http::response('Gateway timeout', 504)]);
        $user = $this->customer();
        $bill = $this->bills()->pay($user, ['type' => 'airtime', 'provider' => 'mtn', 'recipient' => '08031234567', 'amount' => 1000]);

        Sanctum::actingAs(Admin::create(['name' => 'Finance', 'email' => 'finance@test.com', 'password' => 'Password12345', 'role' => 'finance'])->fresh());

        $this->postJson("/api/admin/bill-payments/{$bill->id}/resolve", ['happened' => false, 'notes' => 'short'])->assertStatus(422);
        $this->postJson("/api/admin/bill-payments/{$bill->id}/resolve", ['happened' => false, 'notes' => 'Not on the DataStation dashboard'])->assertOk();

        $this->assertSame(BillPayment::REVERSED, $bill->fresh()->status);
        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);

        // Only once.
        $this->postJson("/api/admin/bill-payments/{$bill->id}/resolve", ['happened' => false, 'notes' => 'Not on the DataStation dashboard'])->assertStatus(422);
    }

    public function test_support_cannot_resolve_bills(): void
    {
        Sanctum::actingAs(Admin::create(['name' => 'Support', 'email' => 'support@test.com', 'password' => 'Password12345', 'role' => 'support'])->fresh());

        $this->getJson('/api/admin/bill-payments')->assertStatus(403);
    }
}
