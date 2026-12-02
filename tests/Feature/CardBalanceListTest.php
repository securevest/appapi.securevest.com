<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Device;
use App\Models\User;
use App\Models\VirtualCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class CardBalanceListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cards.enabled' => true]);
        Cache::flush();

        // Same as the other API tests: no app-origin header, ledger check,
        // screening or rate limits here.
        $aliases = app('router')->getMiddleware();

        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    private function customer(): array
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

        $user->forceFill(['status' => 'active', 'tier' => 1, 'bvn_verified_at' => now(), 'card_holder_id' => 'holder-1'])->save();

        $deviceId = 'device-' . $suffix;

        Device::create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'platform' => 'ios',
            'device_model' => 'iPhone18,1',
            'is_trusted' => true,
            'last_used_at' => now(),
        ]);

        return [$user->fresh(), $user->createToken($deviceId)->plainTextToken];
    }

    private function card(User $user, array $attrs = []): VirtualCard
    {
        return VirtualCard::create($attrs + [
            'user_id' => $user->id,
            'card_id' => 'card-' . Str::random(8),
            'card_type' => 'VISA',
            'masked_pan' => '411111******1111',
            'status' => VirtualCard::ACTIVE,
            'balance' => 10,
            'balance_updated_at' => now()->subHours(2),
        ]);
    }

    private function swychr(array $routes): void
    {
        Http::fake(['*/admin/login' => Http::response(['token' => 'test-token'])] + $routes);
    }

    public function test_list_shows_the_live_balance_and_saves_it(): void
    {
        [$user, $token] = $this->customer();
        $card = $this->card($user);

        $this->swychr(['*/get_virtual_card_details*' => Http::response(['card_list' => [
            'card_id' => $card->card_id, 'balance' => 42.5,
            'encrypted_cardnumber' => '4111111111111111', 'encrypted_cvv' => '123',
        ]])]);

        $response = $this->withToken($token)->getJson('/api/cards')->assertOk();

        $this->assertEquals(42.5, (float) $response->json('cards.0.balance'));
        $this->assertTrue($response->json('cards.0.balance_live'));
        $this->assertSame('42.50', (string) $card->fresh()->balance);

        // The full number and CVV Swychr sent back never reach the list.
        $this->assertStringNotContainsString('4111111111111111', $response->getContent());
        $this->assertNull($response->json('cards.0.cvv'));
    }

    public function test_list_falls_back_to_the_saved_balance_when_swychr_is_down(): void
    {
        [$user, $token] = $this->customer();
        $card = $this->card($user);

        $this->swychr(['*/get_virtual_card_details*' => Http::response(['message' => 'error'], 500)]);

        $response = $this->withToken($token)->getJson('/api/cards')->assertOk();

        $this->assertEquals(10, (float) $response->json('cards.0.balance'));
        $this->assertFalse($response->json('cards.0.balance_live'));
        $this->assertNotNull($response->json('cards.0.balance_updated_at'));
        $this->assertTrue($card->fresh()->balance_updated_at->lt(now()->subHour()));
    }

    public function test_a_balance_seen_seconds_ago_is_not_fetched_again(): void
    {
        [$user, $token] = $this->customer();
        $this->card($user, ['balance' => 7, 'balance_updated_at' => now()->subSeconds(5)]);

        $this->swychr(['*/get_virtual_card_details*' => Http::response(['card_list' => ['card_id' => 'x', 'balance' => 99]])]);

        $response = $this->withToken($token)->getJson('/api/cards')->assertOk();

        $this->assertEquals(7, (float) $response->json('cards.0.balance'));
        $this->assertTrue($response->json('cards.0.balance_live'));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'get_virtual_card_details'));
    }

    public function test_closed_cards_are_not_listed_or_fetched(): void
    {
        [$user, $token] = $this->customer();
        $this->card($user, ['status' => VirtualCard::TERMINATED]);

        $this->swychr([]);

        $this->withToken($token)->getJson('/api/cards')->assertOk()->assertJsonCount(0, 'cards');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'get_virtual_card_details'));
    }
}
