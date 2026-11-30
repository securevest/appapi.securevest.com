<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The Overview page: every admin gets customers and VFD status; each
 * "needs attention" section only goes to the roles that can act on it.
 */
class AdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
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

    private function customer(int $tier): User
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

        $user->forceFill(['status' => 'active', 'tier' => $tier])->save();

        return $user;
    }

    public function test_super_admin_sees_every_section(): void
    {
        $this->customer(0);
        $this->customer(1);
        $this->customer(1);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->getJson('/api/admin/overview')
            ->assertOk()
            ->assertJsonPath('customers.total', 3)
            ->assertJsonPath('customers.by_tier.1', 2)
            ->assertJsonStructure([
                'vfd' => ['enabled', 'keys_configured'],
                'customers' => ['total', 'new_today', 'new_7_days', 'by_tier'],
                'attention' => ['kyc_reviews', 'bills_review', 'reconciliation', 'frozen_wallets'],
                'money' => ['money_in_today', 'money_out_today', 'transactions_today', 'wallets_total'],
                'pool',
            ]);
    }

    public function test_each_role_only_gets_what_it_can_act_on(): void
    {
        Sanctum::actingAs($this->admin('compliance'));
        $compliance = $this->getJson('/api/admin/overview')->assertOk()->json();
        $this->assertArrayHasKey('kyc_reviews', $compliance['attention']);
        $this->assertArrayHasKey('frozen_wallets', $compliance['attention']);
        $this->assertArrayNotHasKey('bills_review', $compliance['attention']);
        $this->assertArrayNotHasKey('money', $compliance);

        Sanctum::actingAs($this->admin('finance'));
        $finance = $this->getJson('/api/admin/overview')->assertOk()->json();
        $this->assertArrayHasKey('bills_review', $finance['attention']);
        $this->assertArrayHasKey('money', $finance);
        $this->assertArrayNotHasKey('kyc_reviews', $finance['attention']);

        Sanctum::actingAs($this->admin('support'));
        $support = $this->getJson('/api/admin/overview')->assertOk()->json();
        $this->assertSame([], $support['attention']);
        $this->assertArrayHasKey('customers', $support);
        $this->assertArrayNotHasKey('money', $support);
    }
}
