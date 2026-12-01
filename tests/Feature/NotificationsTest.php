<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserNotification;
use App\Observers\TransactionObserver;
use App\Services\CustomerNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationsTest extends TestCase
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

    public function test_customer_lists_and_reads_their_notifications(): void
    {
        $user = $this->customer();
        $other = $this->customer();

        CustomerNotifier::send($user->id, UserNotification::KYC, "You're verified", 'Tier 1');
        CustomerNotifier::send($user->id, UserNotification::MONEY_IN, 'Money received', '₦5,000.00 was added to your wallet.');
        CustomerNotifier::send($other->id, UserNotification::MONEY_IN, 'Not yours', 'Someone else');

        Sanctum::actingAs($user);

        $list = $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 2)
            ->assertJsonCount(2, 'notifications.data')
            ->assertJsonPath('notifications.data.0.title', 'Money received')
            ->json('notifications.data');

        $this->postJson("/api/notifications/{$list[0]['id']}/read")->assertOk()->assertJsonPath('unread_count', 1);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('unread_count', 1);

        $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 0);
        $this->assertSame(0, UserNotification::where('user_id', $user->id)->whereNull('read_at')->count());

        // Someone else's notification is left alone and can't be read.
        $this->assertSame(1, UserNotification::where('user_id', $other->id)->whereNull('read_at')->count());
        $theirs = UserNotification::where('user_id', $other->id)->first();
        $this->postJson("/api/notifications/{$theirs->id}/read")->assertNotFound();
    }

    public function test_successful_money_movements_notify_the_customer_once(): void
    {
        $user = $this->customer();
        $observer = new TransactionObserver();

        $credit = new Transaction(['user_id' => $user->id, 'type' => 'credit', 'currency' => 'NGN', 'amount' => 5000, 'total_amount' => 5000, 'status' => 'successful', 'narration' => 'From John Bello', 'reference' => 'TX-1']);
        $observer->created($credit);

        $pending = new Transaction(['user_id' => $user->id, 'type' => 'debit', 'currency' => 'NGN', 'amount' => 1000, 'total_amount' => 1060, 'status' => 'pending', 'reference' => 'TX-2']);
        $observer->created($pending);

        $notes = UserNotification::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(1, $notes);
        $this->assertSame(UserNotification::MONEY_IN, $notes[0]->type);
        $this->assertStringContainsString('₦5,000.00', $notes[0]->body);
        $this->assertStringContainsString('From John Bello', $notes[0]->body);
    }
}
