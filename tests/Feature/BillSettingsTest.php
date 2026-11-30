<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Bills\DataPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The data plan markup is set by finance in Settings, not BILLS_DATA_MARKUP.
 * MostCheapest's plan 101 costs ₦280.
 */
class BillSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bills.data.plans_file' => storage_path('framework/no-such-plans-file.json'),
            'bills.data.overrides_file' => storage_path('framework/no-such-overrides-file.json'),
            'bills.mostcheapest.base_url' => 'https://mc.test',
            'bills.mostcheapest.key' => 'mc-key',
        ]);

        Cache::flush();
        $this->withoutMiddleware(ThrottleRequests::class);

        Http::fake([
            'mc.test/api/user/' => Http::response([
                'user' => ['username' => 'securevest'],
                'Dataplans' => ['MTN_PLAN' => ['ALL' => [
                    ['id' => 101, 'plan' => '1.0GB', 'plan_amount' => '280', 'plan_type' => 'SME', 'month_validate' => '30 days', 'plan_network' => 'MTN'],
                ]]],
            ]),
        ]);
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

    private function priceOfPlan101(): float
    {
        return (float) app(DataPlanService::class)->find(101)['price'];
    }

    public function test_starting_markup_comes_from_the_old_setting(): void
    {
        // The migration copied BILLS_DATA_MARKUP (₦20 by default).
        $this->assertSame(300.0, $this->priceOfPlan101());
    }

    public function test_finance_changes_the_markup_and_prices_follow(): void
    {
        $this->priceOfPlan101(); // warm the caches

        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/settings/bills/data_markup', ['value' => 35, 'reason' => 'MostCheapest raised prices'])
            ->assertOk();

        $this->assertSame(315.0, $this->priceOfPlan101());

        $response = $this->getJson('/api/admin/bill-providers/data-plans')->assertOk();
        $this->assertEquals(35, $response->json('markup'));
    }

    public function test_markup_range_and_who_can_change_it(): void
    {
        Sanctum::actingAs($this->admin('finance'));
        $this->putJson('/api/admin/settings/bills/data_markup', ['value' => 5000, 'reason' => 'Far too high'])->assertStatus(422);

        Sanctum::actingAs($this->admin('support'));
        $this->putJson('/api/admin/settings/bills/data_markup', ['value' => 25, 'reason' => 'Support cannot do this'])->assertStatus(403);
    }
}
