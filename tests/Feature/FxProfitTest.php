<?php

namespace Tests\Feature;

use App\Models\CurrencyConversion;
use App\Models\FxSetting;
use App\Models\User;
use App\Services\CurrencyConversionService;
use App\Services\FxSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class FxProfitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        // VFD off: conversions complete at once.
        config(['fx.enabled' => true, 'vfd.enabled' => false]);

        $this->rates(1650, 1600, 1620);
    }

    private function rates(float $buy, float $sell, float $cost): void
    {
        foreach (['usd_buy_rate' => $buy, 'usd_sell_rate' => $sell, 'usd_cost_rate' => $cost, 'max_usd_balance' => 1000] as $key => $value) {
            FxSetting::updateOrCreate(['key' => $key], ['value' => $value])->touch();
        }

        app(FxSettings::class)->forget();
    }

    private function customer(string $ngn = '100000.00', string $usd = '0.00'): User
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

        $user->forceFill(['status' => 'active', 'tier' => 1, 'ngn_balance' => $ngn, 'usd_balance' => $usd])->save();

        return $user->fresh();
    }

    public function test_naira_to_dollars_profit(): void
    {
        $c = app(CurrencyConversionService::class)->convert($this->customer(), CurrencyConversion::NGN_TO_USD, 16500);

        $this->assertSame(CurrencyConversion::COMPLETED, $c->status);
        $this->assertSame('10.00', (string) $c->usd_amount);
        $this->assertSame('1620.00', (string) $c->cost_rate);
        $this->assertSame('300.00', (string) $c->profit); // 16,500 - 10 x 1,620
    }

    public function test_dollars_to_naira_profit(): void
    {
        $c = app(CurrencyConversionService::class)->convert($this->customer('0.00', '10.00'), CurrencyConversion::USD_TO_NGN, 10);

        $this->assertSame(CurrencyConversion::COMPLETED, $c->status);
        $this->assertSame('16000.00', (string) $c->ngn_amount);
        $this->assertSame('200.00', (string) $c->profit); // 10 x 1,620 - 16,000
    }

    public function test_no_cost_rate_means_no_profit_recorded(): void
    {
        $this->rates(1650, 1600, 0);

        $c = app(CurrencyConversionService::class)->convert($this->customer(), CurrencyConversion::NGN_TO_USD, 16500);

        $this->assertSame(CurrencyConversion::COMPLETED, $c->status);
        $this->assertNull($c->cost_rate);
        $this->assertNull($c->profit);
    }
}
