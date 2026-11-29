<?php

namespace Tests\Feature;

use App\Models\CardOperation;
use App\Models\User;
use App\Models\VirtualCard;
use App\Services\Cards\CardMoneyService;
use App\Services\FxSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * VFD is switched off here, so Naira payments are taken from the wallet only.
 * Card settings from the migration: creation fee $1, minimum first funding $2,
 * funding fee 2%, withdrawal fee 3%. Dollar buy rate ₦1,650.
 */
class VirtualCardMoneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cards.enabled' => true, 'fx.enabled' => true, 'vfd.enabled' => false]);
        Cache::flush();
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
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);

        $user->forceFill($attrs + [
            'status' => 'active',
            'tier' => 1,
            'bvn_verified_at' => now(),
            'card_holder_id' => 'holder-1',
            'ngn_balance' => 40000,
            'usd_balance' => 20,
        ])->save();

        return $user->fresh();
    }

    private function card(User $user, string $type = 'VISA'): VirtualCard
    {
        return VirtualCard::create([
            'user_id' => $user->id,
            'card_id' => 'card-' . Str::random(8),
            'card_type' => $type,
            'masked_pan' => '411111******1111',
            'status' => VirtualCard::ACTIVE,
        ]);
    }

    private function money(): CardMoneyService
    {
        return app(CardMoneyService::class);
    }

    private function swychr(array $routes): void
    {
        Http::fake(['*/admin/login' => Http::response(['token' => 'test-token'])] + $routes);
    }

    private function issued(): array
    {
        return ['*/vcard_purchase_card' => Http::response(['card_list' => [
            'card_id' => 'new-card', 'masked_pan' => '411111******2222', 'expiry' => '12/28',
            'currency' => 'USD', 'balance' => 5, 'status' => 'Active',
        ]])];
    }

    public function test_create_paid_in_dollars(): void
    {
        $this->swychr($this->issued());
        $user = $this->customer();

        $op = $this->money()->create($user, 'VISA', 5, 'USD');

        $this->assertSame(CardOperation::COMPLETED, $op->status);
        $this->assertSame('6.00', (string) $op->usd_total);
        $this->assertSame('14.00', (string) $user->fresh()->usd_balance);
        $this->assertSame('new-card', VirtualCard::findOrFail($op->virtual_card_id)->card_id);
    }

    public function test_create_paid_in_naira_uses_the_buy_rate(): void
    {
        $this->swychr($this->issued());
        $user = $this->customer();

        $op = $this->money()->create($user, 'VISA', 5, 'NGN');

        // ($5 + $1 fee) x ₦1,650 = ₦9,900
        $this->assertSame(CardOperation::COMPLETED, $op->status);
        $this->assertSame('9900.00', (string) $op->ngn_amount);
        $this->assertSame('30100.00', (string) $user->fresh()->ngn_balance);
        $this->assertSame('20.00', (string) $user->fresh()->usd_balance);
    }

    public function test_a_refused_card_gives_everything_back(): void
    {
        $this->swychr(['*/vcard_purchase_card' => Http::response(['message' => 'Insufficient float'], 422)]);
        $user = $this->customer();

        $op = $this->money()->create($user, 'VISA', 5, 'USD');

        $this->assertSame(CardOperation::REVERSED, $op->status);
        $this->assertSame('20.00', (string) $user->fresh()->usd_balance);
        $this->assertSame(0, VirtualCard::count());
    }

    public function test_an_unclear_answer_is_held_for_review_not_refunded(): void
    {
        $this->swychr(['*/vcard_purchase_card' => Http::response('Gateway timeout', 504)]);
        $user = $this->customer();

        $op = $this->money()->create($user, 'VISA', 5, 'USD');

        $this->assertSame(CardOperation::REVIEW, $op->status);
        $this->assertSame('14.00', (string) $user->fresh()->usd_balance); // still taken: an admin decides
        $this->assertSame(0, VirtualCard::count());
    }

    public function test_funding_charges_the_percentage_fee(): void
    {
        $this->swychr(['*/recharge_vcard' => Http::response(['vcard' => ['balance' => 15]])]);
        $user = $this->customer();
        $card = $this->card($user);

        $op = $this->money()->fund($user, $card, 10, 'USD');

        // $10 + 2% = $10.20
        $this->assertSame(CardOperation::COMPLETED, $op->status);
        $this->assertSame('10.20', (string) $op->usd_total);
        $this->assertSame('9.80', (string) $user->fresh()->usd_balance);
        $this->assertSame('15.00', (string) $card->fresh()->balance);
    }

    public function test_withdrawal_credits_the_dollar_wallet_after_the_fee(): void
    {
        $this->swychr([
            '*/get_virtual_card_details*' => Http::response(['card_list' => ['card_id' => 'x', 'balance' => 10]]),
            '*/withdraw_fund' => Http::response(['vcard' => ['balance' => 5]]),
        ]);
        $user = $this->customer();
        $card = $this->card($user);

        $op = $this->money()->withdraw($user, $card, 5);

        // $5 - 3% = $4.85
        $this->assertSame(CardOperation::COMPLETED, $op->status);
        $this->assertSame('24.85', (string) $user->fresh()->usd_balance);
    }

    public function test_cannot_withdraw_more_than_the_card_holds(): void
    {
        $this->swychr(['*/get_virtual_card_details*' => Http::response(['card_list' => ['card_id' => 'x', 'balance' => 3]])]);
        $user = $this->customer();

        $this->expectException(ValidationException::class);
        $this->money()->withdraw($user, $this->card($user), 5);
    }

    public function test_one_card_of_each_type_and_frozen_cards_cannot_be_funded(): void
    {
        $this->swychr($this->issued());
        $user = $this->customer();
        $visa = $this->card($user, 'VISA');

        try {
            $this->money()->create($user, 'VISA', 5, 'USD');
            $this->fail('A second VISA card was allowed.');
        } catch (ValidationException) {
            // expected
        }

        $visa->forceFill(['status' => VirtualCard::FROZEN])->save();

        $this->expectException(ValidationException::class);
        $this->money()->fund($user, $visa->fresh(), 5, 'USD');
    }
}
