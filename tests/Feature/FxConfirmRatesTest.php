<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\FxSetting;
use App\Models\SettingChange;
use App\Services\CurrencyConversionService;
use App\Services\FxSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Dollar rates older than 24 hours pause conversion. Finance can confirm
 * unchanged rates to restart the clock, and the limit can't go above 24.
 */
class FxConfirmRatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['fx.enabled' => true]);
        $this->withoutMiddleware(ThrottleRequests::class);
        Cache::flush();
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

    /** Rates set $hoursAgo hours ago (direct DB write, so updated_at sticks). */
    private function rates(float $buy, float $sell, int $hoursAgo, ?int $maxAge = null): void
    {
        $when = now()->subHours($hoursAgo);
        DB::table('fx_settings')->where('key', 'usd_buy_rate')->update(['value' => $buy, 'updated_at' => $when]);
        DB::table('fx_settings')->where('key', 'usd_sell_rate')->update(['value' => $sell, 'updated_at' => $when]);

        if ($maxAge !== null) {
            DB::table('fx_settings')->where('key', 'max_rate_age_hours')->update(['value' => $maxAge]);
        }

        app(FxSettings::class)->forget();
    }

    private function available(): bool
    {
        return app(CurrencyConversionService::class)->rates()['available'];
    }

    public function test_rates_older_than_24_hours_pause_conversion_until_confirmed(): void
    {
        $this->rates(1650, 1600, 30);
        $this->assertFalse($this->available());

        Sanctum::actingAs($this->admin('finance'));

        $this->postJson('/api/admin/settings/fx/confirm-rates', ['reason' => 'Market rate unchanged today'])
            ->assertOk()
            ->assertJsonFragment(['message' => "Today's rates confirmed: buy ₦1,650.00, sell ₦1,600.00. Conversions are open for the next 24 hours."]);

        $this->assertTrue($this->available());
        $this->assertSame('1650.00', (string) FxSetting::find('usd_buy_rate')->value);
        $this->assertSame(2, SettingChange::where('group', 'fx')->where('reason', 'like', 'Confirmed unchanged:%')->count());
    }

    public function test_cannot_confirm_rates_that_are_missing_or_out_of_order(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->rates(0, 0, 30);
        $this->postJson('/api/admin/settings/fx/confirm-rates', ['reason' => 'Trying with no rates'])->assertStatus(422);

        $this->rates(1600, 1650, 30);
        $this->postJson('/api/admin/settings/fx/confirm-rates', ['reason' => 'Trying with bad rates'])->assertStatus(422);
        $this->assertFalse($this->available());
    }

    public function test_the_age_limit_cannot_go_above_24_hours(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/settings/fx/max_rate_age_hours', ['value' => 48, 'reason' => 'Trying a longer window'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('value');

        // Even an old value above 24 already in the database is treated as 24.
        $this->rates(1650, 1600, 30, maxAge: 72);
        $this->assertSame(24, app(FxSettings::class)->maxRateAgeHours());
        $this->assertFalse($this->available());
    }

    public function test_support_cannot_confirm_rates(): void
    {
        $this->rates(1650, 1600, 30);
        Sanctum::actingAs($this->admin('support'));

        $this->postJson('/api/admin/settings/fx/confirm-rates', ['reason' => 'Support should not do this'])->assertForbidden();
    }
}
