<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransactionHistoryTest extends TestCase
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

    private function tx(User $user, string $type, float $amount, string $status = 'successful', string $narration = 'Test', ?string $when = null): Transaction
    {
        $t = Transaction::create([
            'reference' => 'TXN-' . Str::upper(Str::random(10)),
            'user_id' => $user->id,
            'type' => $type,
            'channel' => 'app',
            'currency' => 'NGN',
            'amount' => $amount,
            'fee' => 0,
            'total_amount' => $amount,
            'ngn_balance_before' => 0,
            'ngn_balance_after' => 0,
            'usd_balance_before' => 0,
            'usd_balance_after' => 0,
            'status' => $status,
            'narration' => $narration,
            'initiated_at' => now(),
        ]);

        if ($when) {
            $t->forceFill(['created_at' => $when])->saveQuietly();
        }

        return $t;
    }

    public function test_filters_search_and_summary(): void
    {
        $user = $this->customer();
        $other = $this->customer();

        $this->tx($user, 'credit', 5000, narration: 'Salary from Acme');
        $this->tx($user, 'debit', 1500, narration: 'Airtime MTN');
        $this->tx($user, 'debit', 700, 'failed', 'Data plan');
        $this->tx($user, 'debit', 300, narration: 'Old one', when: now()->subDays(40)->toDateTimeString());
        $this->tx($other, 'credit', 99999, narration: 'Not mine');

        Sanctum::actingAs($user);

        $all = $this->getJson('/api/transactions')->assertOk();
        $this->assertSame(4, $all->json('total'));
        $this->assertEquals(5000, $all->json('summary.money_in'));
        $this->assertEquals(1800, $all->json('summary.money_out')); // failed one not counted

        $this->getJson('/api/transactions?type=credit')->assertJsonPath('total', 1);
        $this->getJson('/api/transactions?status=failed')->assertJsonPath('total', 1);
        $this->getJson('/api/transactions?search=airtime')->assertJsonPath('total', 1);

        $from = now('Africa/Lagos')->subDays(7)->toDateString();
        $to = now('Africa/Lagos')->toDateString();
        $this->getJson("/api/transactions?from={$from}&to={$to}")->assertJsonPath('total', 3);
    }

    public function test_bad_filters_are_refused(): void
    {
        Sanctum::actingAs($this->customer());

        $this->getJson('/api/transactions?status=lost')->assertStatus(422);
        $this->getJson('/api/transactions?from=2026-12-10&to=2026-12-01')->assertStatus(422);
    }
}
