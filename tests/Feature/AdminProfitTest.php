<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CurrencyConversion;
use App\Models\TransferOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminProfitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . Str::lower(Str::random(4)) . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    private function customer(): User
    {
        $suffix = Str::lower(Str::random(6));

        return User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);
    }

    private function transfer(User $user, string $profit, $completedAt, string $status = TransferOrder::SUCCESSFUL): TransferOrder
    {
        $o = TransferOrder::create([
            'user_id' => $user->id,
            'kind' => 'bank',
            'reference' => 'TRF-' . Str::upper(Str::random(16)),
            'bank_name' => 'GTBank',
            'amount' => 5000,
            'securevest_fee' => $profit,
            'fee_total' => 75,
            'total' => 5075,
            'status' => $status,
            'fee_status' => TransferOrder::FEE_NOT_NEEDED,
        ]);

        $o->forceFill(['profit' => $profit, 'completed_at' => $completedAt])->save();

        return $o;
    }

    private function conversion(User $user, string $profit, $completedAt): CurrencyConversion
    {
        return CurrencyConversion::create([
            'user_id' => $user->id,
            'reference' => 'FX-' . Str::upper(Str::random(16)),
            'direction' => CurrencyConversion::NGN_TO_USD,
            'ngn_amount' => 16500,
            'usd_amount' => 10,
            'rate' => 1650,
            'cost_rate' => 1620,
            'profit' => $profit,
            'status' => CurrencyConversion::COMPLETED,
            'completed_at' => $completedAt,
        ]);
    }

    public function test_totals_by_service_and_day_with_filters(): void
    {
        $user = $this->customer();
        $this->transfer($user, '15.00', now()->subDays(1));
        $this->transfer($user, '15.00', now());
        $this->transfer($user, '15.00', now(), TransferOrder::FAILED); // not counted
        $this->transfer($user, '15.00', now()->subDays(20));            // outside the range
        $this->conversion($user, '300.00', now());

        Sanctum::actingAs($this->admin('finance'));

        $res = $this->getJson('/api/admin/profit')->assertOk();

        $this->assertEquals(330, $res->json('summary.total'));
        $this->assertEquals(30, $res->json('summary.by_service.transfers'));
        $this->assertEquals(300, $res->json('summary.by_service.conversion'));
        $this->assertSame(3, $res->json('summary.count'));
        $this->assertCount(7, $res->json('summary.daily'));
        $this->assertEquals(315, collect($res->json('summary.daily'))->last()['total']);
        $this->assertCount(3, $res->json('items'));
        $this->assertSame($user->username, $res->json('items.0.customer'));

        $this->getJson('/api/admin/profit?service=transfers')
            ->assertOk()
            ->assertJsonPath('summary.total', 30);

        $from = now()->subDays(30)->toDateString();
        $this->getJson("/api/admin/profit?service=transfers&from={$from}")
            ->assertOk()
            ->assertJsonPath('summary.total', 45);
    }

    public function test_export_is_a_csv(): void
    {
        $this->transfer($this->customer(), '15.00', now());
        Sanctum::actingAs($this->admin('finance'));

        $res = $this->get('/api/admin/profit/export')->assertOk();
        $csv = $res->streamedContent();

        $this->assertStringContainsString('Completed,Service,Reference', $csv);
        $this->assertStringContainsString('transfers', $csv);
        $this->assertStringContainsString('15.00', $csv);
    }

    public function test_bad_range_is_refused(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->getJson('/api/admin/profit?from=2026-12-10&to=2026-12-01')->assertStatus(422);
        $this->getJson('/api/admin/profit?from=2024-01-01&to=2026-12-01')->assertStatus(422);
    }

    public function test_only_finance_and_super_admin(): void
    {
        Sanctum::actingAs($this->admin('support'));
        $this->getJson('/api/admin/profit')->assertForbidden();

        Sanctum::actingAs($this->admin('super_admin'));
        $this->getJson('/api/admin/profit')->assertOk();
    }
}
