<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityActivityTest extends TestCase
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
        $user->forceFill(['status' => 'active', 'tier' => 0])->save();

        return $user->fresh();
    }

    public function test_center_shows_five_and_the_list_pages_by_twenty(): void
    {
        $user = $this->customer();
        $other = $this->customer();

        for ($i = 0; $i < 25; $i++) {
            ActivityLogger::log(userId: $user->id, action: 'login', description: "Login {$i}");
        }
        ActivityLogger::log(userId: $user->id, action: 'savings_plan_created', description: 'Not a security event');
        ActivityLogger::log(userId: $other->id, action: 'login', description: 'Someone else');

        Sanctum::actingAs($user);

        $this->getJson('/api/security')
            ->assertOk()
            ->assertJsonCount(5, 'activity')
            ->assertJsonPath('activity_has_more', true);

        $this->getJson('/api/security/activity')
            ->assertOk()
            ->assertJsonCount(20, 'activity')
            ->assertJsonPath('has_more', true);

        $this->getJson('/api/security/activity?page=2')
            ->assertOk()
            ->assertJsonCount(5, 'activity')
            ->assertJsonPath('has_more', false);
    }
}
