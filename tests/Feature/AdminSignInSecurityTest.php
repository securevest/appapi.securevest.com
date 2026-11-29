<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SecurityEvent;
use App\Services\SecurityEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminSignInSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function admin(string $role, string $email): Admin
    {
        $admin = Admin::create([
            'name' => 'Test ' . $role,
            'email' => $email,
            'password' => 'Password12345',
            'role' => $role,
        ]);

        $admin->forceFill(['is_active' => true, 'must_change_password' => false])->save();

        return $admin->fresh();
    }

    public function test_five_wrong_passwords_block_admin_sign_in_and_raise_an_event(): void
    {
        $this->withoutMiddleware(); // the route rate limit is not what is tested here
        $admin = $this->admin('finance', 'grace@test.com');

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/admin/login', ['email' => 'grace@test.com', 'password' => 'wrong-password'])
                ->assertStatus(422);
        }

        $res = $this->postJson('/api/admin/login', ['email' => 'grace@test.com', 'password' => 'Password12345'])
            ->assertStatus(422);
        $this->assertStringStartsWith('Too many incorrect attempts', $res->json('errors.email.0'));

        $this->assertSame(1, SecurityEvent::where('admin_id', $admin->id)->where('type', 'admin_login_locked')->count());
    }

    public function test_unknown_admin_emails_get_the_same_block(): void
    {
        $this->withoutMiddleware();

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/admin/login', ['email' => 'nobody@test.com', 'password' => 'wrong-password'])
                ->assertStatus(422);
        }

        $res = $this->postJson('/api/admin/login', ['email' => 'nobody@test.com', 'password' => 'wrong-password'])
            ->assertStatus(422);
        $this->assertStringStartsWith('Too many incorrect attempts', $res->json('errors.email.0'));
        $this->assertSame(0, SecurityEvent::count());
    }

    public function test_five_wrong_codes_raise_an_admin_mfa_event(): void
    {
        $this->withoutMiddleware();
        $admin = $this->admin('finance', 'grace@test.com');

        $token = $this->postJson('/api/admin/login', ['email' => 'grace@test.com', 'password' => 'Password12345'])
            ->assertOk()
            ->json('mfa_token');

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/admin/login/verify', ['mfa_token' => $token, 'code' => '000000'])
                ->assertStatus(422);
        }

        $this->assertTrue(SecurityEvent::where('admin_id', $admin->id)->where('type', 'admin_mfa_locked')->exists());
    }

    public function test_compliance_sees_admin_events_but_not_for_their_own_account(): void
    {
        $finance = $this->admin('finance', 'grace@test.com');
        $compliance = $this->admin('compliance', 'bashir@test.com');

        $theirs = SecurityEvents::recordAdmin($finance, 'admin_login_locked', 'Test event');
        $own = SecurityEvents::recordAdmin($compliance, 'admin_login_locked', 'Test event');

        Sanctum::actingAs($compliance);

        $this->getJson('/api/admin/security-events?who=admins')
            ->assertOk()
            ->assertJsonPath('summary.unreviewed_admin', 2)
            ->assertJsonFragment(['email' => 'grace@test.com']);

        $this->postJson("/api/admin/security-events/{$theirs->id}/reviewed", ['notes' => 'Grace confirmed she mistyped'])
            ->assertOk();

        $this->postJson("/api/admin/security-events/{$own->id}/reviewed", ['notes' => 'Reviewing my own event'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('notes');
    }
}
