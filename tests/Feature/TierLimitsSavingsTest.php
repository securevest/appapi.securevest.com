<?php

namespace Tests\Feature;

use App\Models\AmlAlert;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\SavingsFunding;
use App\Services\TierLimitService;
use App\Services\TierLimits;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * CBN tiered KYC: Tier 1 sends or saves at most ₦50,000 a day and holds at
 * most ₦300,000 in total (wallet + savings). Tier 0 can't move money.
 * Uses the default tier limits.
 */
class TierLimitsSavingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['vfd.enabled' => false]);
        Cache::flush();
        app(TierLimits::class)->forget();
    }

    private function customer(int $tier, float $wallet): User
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

        $user->forceFill(['status' => 'active', 'tier' => $tier, 'ngn_balance' => $wallet])->save();

        return $user->fresh();
    }

    private function plan(User $user, float $saved): SavingsPlan
    {
        $plan = new SavingsPlan();
        $plan->forceFill([
            'user_id' => $user->id,
            'type' => 'flexi',
            'title' => 'Rainy day',
            'currency' => 'NGN',
            'saved_amount' => $saved,
            'interest_rate' => 15,
            'status' => 'active',
        ])->save();

        return $plan;
    }

    private function flexi(User $user, float $amount)
    {
        return app(SavingsFunding::class)->start($user, 'create_flexi', $amount, [
            'title' => 'Flexi',
            'interest_rate' => 15,
            'interest_disabled' => false,
            'auto_debit' => false,
        ], null, 'Flexi savings: Flexi', null, 'starting_amount');
    }

    private function message(\Closure $fn): string
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected the action to be refused.');
    }

    public function test_tier_1_cannot_save_more_than_the_daily_limit(): void
    {
        $user = $this->customer(1, 100000);

        $this->assertStringContainsString('daily transaction limit', $this->message(fn () => $this->flexi($user, 60000)));
        $this->assertSame('100000.00', (string) $user->fresh()->ngn_balance);

        // Within the limit it goes through, and counts towards today's total.
        $this->flexi($user, 40000);
        $this->assertSame(40000.0, app(TierLimitService::class)->amountSpentToday($user->fresh()));
        $this->assertStringContainsString('daily transaction limit', $this->message(fn () => $this->flexi($user->fresh(), 20000)));
    }

    public function test_limit_messages_point_to_the_next_step(): void
    {
        $tier1 = $this->customer(1, 100000);
        $msg = $this->message(fn () => $this->flexi($tier1, 60000));
        $this->assertStringContainsString('You have ₦50,000 left today.', $msg);
        $this->assertStringContainsString('Upgrade to Tier 2 by adding your NIN', $msg);

        $tier2 = $this->customer(2, 300000);
        $this->assertStringContainsString('Upgrade to Tier 3 by verifying your address', $this->message(fn () => $this->flexi($tier2, 250000)));

        $tier3 = $this->customer(3, 2000000);
        $this->assertStringContainsString('Contact our support team', $this->message(fn () => $this->flexi($tier3, 1500000)));

        $limits = app(TierLimitService::class);
        $this->assertStringContainsString('hold up to ₦500,000', $limits->holdLimitMessage($tier1));
        $this->assertStringContainsString('remove the limit', $limits->holdLimitMessage($tier2));
    }

    public function test_tier_0_cannot_save(): void
    {
        $user = $this->customer(0, 10000);

        $this->assertStringContainsString('verify your identity', $this->message(fn () => $this->flexi($user, 1000)));
    }

    public function test_recipient_maximum_counts_their_savings(): void
    {
        $sender = $this->customer(1, 20000);
        $recipient = $this->customer(1, 100000);
        $this->plan($recipient, 195000); // holds ₦295,000 in total

        $this->assertStringContainsString(
            'cannot receive this amount',
            $this->message(fn () => app(TransferService::class)->sendToUser($sender, $recipient, 10000)),
        );

        // ₦5,000 fits exactly.
        app(TransferService::class)->sendToUser($sender, $recipient, 5000);
        $this->assertSame(300000.0, app(TierLimitService::class)->nairaHeld($recipient->fresh()));
    }

    public function test_bank_money_over_the_maximum_raises_one_aml_alert_a_day(): void
    {
        $user = $this->customer(1, 150000);
        $this->plan($user, 200000); // ₦350,000 in total, over ₦300,000

        $limits = app(TierLimitService::class);
        $alert = $limits->flagIfOverMaxBalance($user, 'a ₦150,000.00 bank deposit');

        $this->assertNotNull($alert);
        $this->assertSame('tier_balance_exceeded', $alert->rule);
        $this->assertSame(50000.0, (float) $alert->details['over_by']);

        $limits->flagIfOverMaxBalance($user, 'another deposit');
        $this->assertSame(1, AmlAlert::where('user_id', $user->id)->where('rule', 'tier_balance_exceeded')->count());
    }

    public function test_no_alert_within_the_maximum_or_on_tier_3(): void
    {
        $limits = app(TierLimitService::class);

        $this->assertNull($limits->flagIfOverMaxBalance($this->customer(1, 300000), 'a deposit'));
        $this->assertNull($limits->flagIfOverMaxBalance($this->customer(3, 50000000), 'a deposit'));
    }
}
