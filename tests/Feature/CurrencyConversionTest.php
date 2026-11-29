<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CurrencyConversion;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\FxSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * VFD is switched off here, so conversions complete straight away.
 * Rates from the migration: buy ₦1,650, sell ₦1,600, max $500, min $1.
 */
class CurrencyConversionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['fx.enabled' => true, 'vfd.enabled' => false]);
        app(FxSettings::class)->forget();
    }

    private function customer(array $attrs = []): User
    {
        $suffix = Str::lower(Str::random(6));

        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '080' . random_int(10000000, 99999999),
            'password' => 'Password12345',
        ]);

        $user->forceFill($attrs + ['status' => 'active', 'tier' => 1, 'ngn_balance' => 40000, 'usd_balance' => 0])->save();

        return $user->fresh();
    }

    private function service(): CurrencyConversionService
    {
        return app(CurrencyConversionService::class);
    }

    public function test_naira_to_dollars_uses_the_buy_rate(): void
    {
        $user = $this->customer();

        $c = $this->service()->convert($user, 'ngn_to_usd', 16500);

        $this->assertSame(CurrencyConversion::COMPLETED, $c->status);
        $this->assertSame('10.00', (string) $c->usd_amount);
        $this->assertSame('16500.00', (string) $c->ngn_amount);

        $user->refresh();
        $this->assertSame('23500.00', (string) $user->ngn_balance);
        $this->assertSame('10.00', (string) $user->usd_balance);
    }

    public function test_odd_naira_amounts_give_whole_cents_and_charge_only_their_cost(): void
    {
        $user = $this->customer();

        // ₦2,000 at ₦1,650 = $1.2121… -> $1.21, which costs ₦1,996.50.
        $c = $this->service()->convert($user, 'ngn_to_usd', 2000);

        $this->assertSame('1.21', (string) $c->usd_amount);
        $this->assertSame('1996.50', (string) $c->ngn_amount);
        $this->assertSame('38003.50', (string) $user->fresh()->ngn_balance);
    }

    public function test_dollars_to_naira_uses_the_sell_rate(): void
    {
        $user = $this->customer(['usd_balance' => 10]);

        $c = $this->service()->convert($user, 'usd_to_ngn', 10);

        $this->assertSame(CurrencyConversion::COMPLETED, $c->status);
        $this->assertSame('16000.00', (string) $c->ngn_amount);

        $user->refresh();
        $this->assertSame('56000.00', (string) $user->ngn_balance);
        $this->assertSame('0.00', (string) $user->usd_balance);
    }

    public function test_conversion_is_refused_when_switched_off_or_rates_are_stale(): void
    {
        $user = $this->customer();

        config(['fx.enabled' => false]);
        $this->assertRefused(fn () => $this->service()->convert($user, 'ngn_to_usd', 16500));

        config(['fx.enabled' => true]);
        $this->travel(25)->hours();
        $this->assertRefused(fn () => $this->service()->convert($user, 'ngn_to_usd', 16500));

        $this->assertSame('40000.00', (string) $user->fresh()->ngn_balance);
    }

    public function test_minimum_and_maximum_dollar_balance_are_enforced(): void
    {
        $user = $this->customer(['usd_balance' => 495]);

        $this->assertRefused(fn () => $this->service()->convert($user, 'ngn_to_usd', 1000));  // $0.60, below $1
        $this->assertRefused(fn () => $this->service()->convert($user, 'ngn_to_usd', 16500)); // $10 would pass $500

        $this->assertSame(0, CurrencyConversion::count());
    }

    public function test_finance_cannot_set_the_sell_rate_above_the_buy_rate(): void
    {
        $finance = Admin::create([
            'name' => 'Grace',
            'email' => 'grace@test.com',
            'password' => 'Password12345',
            'role' => 'finance',
        ])->fresh();

        Sanctum::actingAs($finance);

        $this->putJson('/api/admin/settings/fx/usd_sell_rate', ['value' => 1700, 'reason' => 'Testing the rule'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');

        $this->putJson('/api/admin/settings/fx/usd_buy_rate', ['value' => 1700, 'reason' => 'New rate for today'])
            ->assertOk();

        $this->assertSame(1700.0, app(FxSettings::class)->get('usd_buy_rate'));
    }

    private function assertRefused(callable $fn): void
    {
        try {
            $fn();
            $this->fail('The conversion should have been refused.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }
}
