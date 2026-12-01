<?php

namespace Tests\Feature;

use App\Models\CardActivity;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VirtualCard;
use App\Services\Cards\SwychrClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class CardActivitySyncTest extends TestCase
{
    use RefreshDatabase;

    private array $txns = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cards.enabled' => true, 'cards.swychr.email' => 'ops@test.com']);

        $this->mock(SwychrClient::class, function (MockInterface $m) {
            $m->shouldReceive('getCardTransactions')->andReturnUsing(fn () => [
                'success' => true,
                'transactions' => $this->txns,
            ]);
        });
    }

    private function card(): VirtualCard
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

        return VirtualCard::create([
            'user_id' => $user->id,
            'provider' => 'swychr',
            'card_id' => 'card_' . Str::random(8),
            'card_type' => 'VISA',
            'masked_pan' => '4111********1234',
            'currency' => 'USD',
            'balance' => 50,
            'status' => VirtualCard::ACTIVE,
        ]);
    }

    private function txn(string $id, string $merchant = '', float $amount = 10, string $status = 'Success', string $type = 'Debit', float $balanceAfter = 40): array
    {
        return [
            'id' => $id, 'type' => $type, 'status' => $status, 'amount' => $amount, 'currency' => 'USD',
            'description' => null, 'merchant' => $merchant ?: null, 'merchant_city' => null, 'merchant_country' => null,
            'balance_after' => $balanceAfter, 'created_at' => now()->toIso8601String(),
        ];
    }

    public function test_first_check_is_quiet_then_new_charges_alert(): void
    {
        $card = $this->card();

        // Old history: saved, no alerts.
        $this->txns = [$this->txn('t1', 'Spotify', 5)];
        $this->artisan('cards:sync-activity')->assertSuccessful();

        $this->assertSame(1, CardActivity::count());
        $this->assertSame(0, UserNotification::where('user_id', $card->user_id)->count());
        $this->assertNotNull($card->fresh()->activity_synced_at);

        // New charge, a decline and an app top-up (no merchant).
        $this->txns = [
            $this->txn('t1', 'Spotify', 5),
            $this->txn('t2', 'Netflix', 12.99, balanceAfter: 27.01),
            $this->txn('t3', 'Amazon', 80, 'Declined'),
            $this->txn('t4', '', 20, type: 'Credit'),
        ];
        $this->artisan('cards:sync-activity')->assertSuccessful();

        $this->assertSame(4, CardActivity::count());
        $titles = UserNotification::where('user_id', $card->user_id)->pluck('title')->sort()->values()->all();
        $this->assertSame(['Card charged', 'Card payment declined'], $titles);

        // Running again does not repeat alerts.
        $this->artisan('cards:sync-activity')->assertSuccessful();
        $this->assertSame(2, UserNotification::where('user_id', $card->user_id)->count());
    }

    public function test_does_nothing_while_cards_are_off(): void
    {
        config(['cards.enabled' => false]);
        $this->card();
        $this->txns = [$this->txn('t1', 'Spotify')];

        $this->artisan('cards:sync-activity')->assertSuccessful();

        $this->assertSame(0, CardActivity::count());
    }
}
