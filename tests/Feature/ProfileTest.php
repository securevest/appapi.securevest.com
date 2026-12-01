<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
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

    public function test_profile_shows_the_details_and_no_secrets(): void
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
        $user->forceFill(['status' => 'active', 'tier' => 1, 'vfd_account_number' => (string) random_int(1000000000, 9999999999)])->save();

        Sanctum::actingAs($user->fresh());

        $this->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('profile.first_name', 'Ada')
            ->assertJsonPath('profile.email', $user->email)
            ->assertJsonPath('profile.account_number', $user->fresh()->vfd_account_number)
            ->assertJsonMissingPath('profile.bvn')
            ->assertJsonMissingPath('profile.can_change_email');
    }

    public function test_email_cannot_be_changed(): void
    {
        $this->assertFalse(app('router')->getRoutes()->hasNamedRoute('profile.email.start'));
        $uris = collect(app('router')->getRoutes()->getRoutes())->map->uri()->all();
        $this->assertNotContains('api/profile/email/start', $uris);
        $this->assertNotContains('api/profile/email/confirm', $uris);
    }
}
