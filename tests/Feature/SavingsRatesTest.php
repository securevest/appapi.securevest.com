<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\User;
use App\Services\SavingsSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SavingsRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));

        Cache::flush();
    }

    private function customer(): User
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
        $user->forceFill(['status' => 'active', 'tier' => 1])->save();

        return $user->fresh();
    }

    public function test_rates_follow_the_settings(): void
    {
        $settings = app(SavingsSettingsService::class);
        $settings->set('withholding_tax_rate', '7.5');
        $settings->set('fixed_tier_4_rate', '19.5');
        $settings->set('fixed_min_amount', '10000');

        Sanctum::actingAs($this->customer());

        $res = $this->getJson('/api/savings/rates')->assertOk();

        $this->assertEquals(7.5, $res->json('withholding_tax_rate'));
        $this->assertEquals(19.5, $res->json('fixed_tiers.3.rate'));
        $this->assertEquals(365, $res->json('fixed_tiers.3.min_days'));
        $this->assertEquals(10000, $res->json('fixed_min_amount'));
        $this->assertCount(4, $res->json('fixed_tiers'));
    }
}
