<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CurrencyConversion;
use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TierLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminSavingsAndLimitsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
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

    private function plan(User $user, array $attrs): SavingsPlan
    {
        return SavingsPlan::create($attrs + [
            'user_id' => $user->id,
            'title' => 'Rent',
            'currency' => 'NGN',
            'status' => 'active',
        ]);
    }

    private function debit(User $user, string $currency, float $total, string $reference): void
    {
        Transaction::create([
            'reference' => $reference,
            'user_id' => $user->id,
            'type' => 'debit',
            'channel' => 'app',
            'currency' => $currency,
            'amount' => $total,
            'fee' => 0,
            'total_amount' => $total,
            'ngn_balance_before' => 0,
            'ngn_balance_after' => 0,
            'usd_balance_before' => 0,
            'usd_balance_after' => 0,
            'status' => 'successful',
        ]);
    }

    public function test_the_summary_adds_up_active_plans_and_maturities(): void
    {
        $user = $this->customer();

        $this->plan($user, [
            'type' => 'fixed', 'saved_amount' => 100000, 'principal_amount' => 100000,
            'interest_rate' => 18, 'tenure_days' => 365,
            'start_date' => now()->subDays(360)->toDateString(), 'maturity_date' => now()->addDays(5)->toDateString(),
        ]);
        $this->plan($user, ['type' => 'flexi', 'saved_amount' => 20000, 'interest_earned' => 150]);
        $this->plan($user, ['type' => 'target', 'saved_amount' => 5000, 'status' => 'withdrawn']);

        Sanctum::actingAs($this->admin('finance'));

        $res = $this->getJson('/api/admin/savings/summary')
            ->assertOk()
            ->assertJsonPath('types.fixed.plans', 1)
            ->assertJsonPath('types.target.plans', 0)
            ->assertJsonPath('customers_saving', 1)
            ->assertJsonPath('maturing.next_7_days.plans', 1);

        // Money values: compared by value, since JSON may send 120000 or 120000.0.
        $this->assertEquals(120000, $res->json('total_saved'));
        $this->assertEquals(18000, $res->json('fixed_interest_at_maturity.gross'));
    }

    public function test_support_can_view_savings_but_compliance_cannot(): void
    {
        Sanctum::actingAs($this->admin('support'));
        $this->getJson('/api/admin/savings/plans')->assertOk();

        Sanctum::actingAs($this->admin('compliance'));
        $this->getJson('/api/admin/savings/plans')->assertStatus(403);
    }

    public function test_dollar_debits_and_reversed_conversions_do_not_use_the_naira_limit(): void
    {
        $user = $this->customer();
        $limits = app(TierLimitService::class);

        $this->debit($user, 'NGN', 10000, 'T-NGN-1');
        $this->debit($user, 'USD', 500, 'T-USD-1');      // dollars: never counted
        $this->debit($user, 'NGN', 16500, 'FX-TEST-D');  // a conversion that was then reversed

        CurrencyConversion::create([
            'user_id' => $user->id,
            'reference' => 'FX-TEST',
            'direction' => CurrencyConversion::NGN_TO_USD,
            'ngn_amount' => 16500,
            'usd_amount' => 10,
            'rate' => 1650,
            'status' => CurrencyConversion::REVERSED,
        ]);

        $this->assertSame(10000.0, $limits->amountSpentToday($user));
    }
}
