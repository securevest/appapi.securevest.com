<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CardOperation;
use App\Models\User;
use App\Models\VirtualCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cards.enabled' => true, 'vfd.enabled' => false]);
        Cache::flush();

        Http::fake([
            '*/admin/login' => Http::response(['token' => 'test-token']),
            '*/get_virtual_card_details*' => Http::response(['card_list' => [
                'card_id' => 'found-card', 'masked_pan' => '411111******3333', 'expiry' => '12/28', 'balance' => 5, 'status' => 'Active',
            ]]),
            '*/freeze_card' => Http::response(['message' => 'Card freeze successful']),
            '*/unfreeze_card' => Http::response(['message' => 'Card unfreeze successful']),
        ]);
    }

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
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

        $user->forceFill($attrs + ['status' => 'active', 'tier' => 1, 'usd_balance' => 14, 'pin' => '1234'])->save();

        return $user->fresh();
    }

    /** A create paid in dollars that is waiting for review: $6 already taken from the wallet. */
    private function reviewedCreate(User $user): CardOperation
    {
        return CardOperation::create([
            'user_id' => $user->id,
            'reference' => 'CRD-' . Str::upper(Str::random(16)),
            'operation' => CardOperation::CREATE,
            'card_type' => 'VISA',
            'usd_amount' => 5,
            'usd_fee' => 1,
            'usd_total' => 6,
            'paid_in' => 'USD',
            'status' => CardOperation::REVIEW,
            'debit_transaction_id' => 999,
        ]);
    }

    public function test_finance_confirms_a_card_was_created(): void
    {
        $user = $this->customer();
        $op = $this->reviewedCreate($user);
        Sanctum::actingAs($this->admin('finance'));

        $this->postJson("/api/admin/cards/operations/{$op->id}/resolve", ['outcome' => 'happened', 'notes' => 'Card found on the Swychr dashboard'])
            ->assertStatus(422)->assertJsonValidationErrors('card_id');

        $this->postJson("/api/admin/cards/operations/{$op->id}/resolve", [
            'outcome' => 'happened',
            'card_id' => 'found-card',
            'notes' => 'Card found on the Swychr dashboard',
        ])->assertOk();

        $this->assertSame(CardOperation::COMPLETED, $op->fresh()->status);
        $this->assertSame('found-card', VirtualCard::where('user_id', $user->id)->value('card_id'));
        $this->assertSame('14.00', (string) $user->fresh()->usd_balance);
    }

    public function test_finance_confirms_it_did_not_happen_and_the_customer_is_refunded(): void
    {
        $user = $this->customer();
        $op = $this->reviewedCreate($user);
        Sanctum::actingAs($this->admin('finance'));

        $this->postJson("/api/admin/cards/operations/{$op->id}/resolve", [
            'outcome' => 'did_not_happen',
            'notes' => 'No card on the Swychr dashboard for this customer',
        ])->assertOk();

        $this->assertSame(CardOperation::REVERSED, $op->fresh()->status);
        $this->assertSame('20.00', (string) $user->fresh()->usd_balance);

        // Only once.
        $this->postJson("/api/admin/cards/operations/{$op->id}/resolve", [
            'outcome' => 'did_not_happen',
            'notes' => 'Trying to refund a second time',
        ])->assertStatus(422);

        $this->assertSame('20.00', (string) $user->fresh()->usd_balance);
    }

    public function test_support_can_view_but_not_resolve(): void
    {
        $op = $this->reviewedCreate($this->customer());
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/cards/operations?status=review')->assertOk()->assertJsonPath('operations.data.0.id', $op->id);

        $this->postJson("/api/admin/cards/operations/{$op->id}/resolve", ['outcome' => 'did_not_happen', 'notes' => 'Should not be allowed'])
            ->assertStatus(403);
    }

    public function test_a_card_frozen_by_securevest_cannot_be_unfrozen_by_the_customer(): void
    {
        $user = $this->customer();
        $card = VirtualCard::create([
            'user_id' => $user->id, 'card_id' => 'c-1', 'card_type' => 'VISA', 'masked_pan' => '411111******1111', 'status' => VirtualCard::ACTIVE,
        ]);

        Sanctum::actingAs($this->admin('support'));
        $this->postJson("/api/admin/cards/{$card->id}/freeze", ['reason' => 'Customer reported fraud'])->assertOk();
        $this->assertSame(VirtualCard::FROZEN, $card->fresh()->status);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\Cards\CardService::class)->unfreeze($card->fresh());
    }
}
