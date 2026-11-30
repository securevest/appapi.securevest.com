<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Admin;
use App\Models\User;
use App\Services\TierLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tier limits come from Settings (tier_limit_settings), start at the values
 * agreed with VFD, and are shown to customers on the Account limits screen.
 */
class TierLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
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

        $user->forceFill([
            'status' => 'active',
            'tier' => $tier,
            'bvn_verified_at' => $tier >= 1 ? now() : null,
            'nin_verified_at' => $tier >= 2 ? now() : null,
            'address_verified_at' => $tier >= 3 ? now() : null,
        ])->save();

        return $user->fresh();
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

    public function test_starting_limits_match_what_was_agreed_with_vfd(): void
    {
        $service = app(TierLimitService::class);

        $this->assertSame(0.0, $service->dailyLimitFor($this->customer(0)));
        $this->assertSame(50000.0, $service->dailyLimitFor($this->customer(1)));
        $this->assertSame(200000.0, $service->dailyLimitFor($this->customer(2)));
        $this->assertSame(1000000.0, $service->dailyLimitFor($this->customer(3)));

        $this->assertSame(0.0, $service->maxBalanceFor($this->customer(0)));
        $this->assertSame(300000.0, $service->maxBalanceFor($this->customer(1)));
        $this->assertSame(500000.0, $service->maxBalanceFor($this->customer(2)));
        $this->assertNull($service->maxBalanceFor($this->customer(3)));
    }

    public function test_tiers_screen_shows_where_the_customer_is_and_what_is_next(): void
    {
        Sanctum::actingAs($this->customer(1));

        $this->getJson('/api/kyc/tiers')
            ->assertOk()
            ->assertJson([
                'current_tier' => 1,
                'daily_limit' => 50000,
                'max_balance' => 300000,
                'spent_today' => 0,
                'remaining_today' => 50000,
                'next_step' => 'nin',
                'tiers' => [
                    ['tier' => 1, 'status' => 'current', 'daily_limit' => 50000, 'max_balance' => 300000],
                    ['tier' => 2, 'status' => 'next', 'daily_limit' => 200000, 'max_balance' => 500000],
                    ['tier' => 3, 'status' => 'locked', 'daily_limit' => 1000000, 'max_balance' => null],
                ],
            ])
            ->assertJsonPath('tiers.0.requirements.0.done', true)
            ->assertJsonPath('tiers.1.requirements.0.key', 'nin')
            ->assertJsonPath('tiers.1.requirements.0.done', false);
    }

    public function test_finance_changes_a_limit_and_customers_see_it_at_once(): void
    {
        $customer = $this->customer(2);
        app(TierLimitService::class)->dailyLimitFor($customer); // warm the cache

        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/settings/limits/tier_2_daily_limit', ['value' => 250000, 'reason' => 'Agreed with VFD on 30 November'])
            ->assertOk();

        $this->assertSame(250000.0, app(TierLimitService::class)->dailyLimitFor($customer));

        Sanctum::actingAs($customer);
        // JSON drops the ".0", so compare the number, not its PHP type.
        $response = $this->getJson('/api/kyc/tiers')->assertOk();
        $this->assertEquals(250000, $response->json('tiers.1.daily_limit'));
    }

    public function test_a_tier_cannot_allow_less_than_the_one_below(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/settings/limits/tier_1_daily_limit', ['value' => 300000, 'reason' => 'Testing the order rule'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');

        $this->putJson('/api/admin/settings/limits/tier_2_max_balance', ['value' => 100000, 'reason' => 'Testing the order rule'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');
    }

    public function test_tier_3_balance_can_be_capped_and_uncapped(): void
    {
        $customer = $this->customer(3);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/settings/limits/tier_3_max_balance', ['value' => 5000000, 'reason' => 'Cap for now'])->assertOk();
        $this->assertSame(5000000.0, app(TierLimitService::class)->maxBalanceFor($customer));

        $this->putJson('/api/admin/settings/limits/tier_3_max_balance', ['value' => 0, 'reason' => 'Back to no cap'])->assertOk();
        $this->assertNull(app(TierLimitService::class)->maxBalanceFor($customer));
    }

    public function test_settings_list_includes_limits_and_compliance_cannot_change_them(): void
    {
        Sanctum::actingAs($this->admin('finance'));
        $this->getJson('/api/admin/settings')->assertOk()->assertJsonCount(6, 'groups.limits');

        Sanctum::actingAs($this->admin('compliance'));
        $this->putJson('/api/admin/settings/limits/tier_1_daily_limit', ['value' => 40000, 'reason' => 'Not allowed'])->assertStatus(403);
    }
}
