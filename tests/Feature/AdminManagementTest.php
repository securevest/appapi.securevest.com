<?php

namespace Tests\Feature;

use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminManagementTest extends TestCase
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

    public function test_a_new_admin_gets_no_known_password_and_must_set_their_own(): void
    {
        Sanctum::actingAs($this->admin('super_admin', 'owner@test.com'));

        $this->postJson('/api/admin/admins', [
            'name' => 'Jude',
            'email' => 'Jude@Test.com',
            'role' => 'support',
            'reason' => 'New support officer',
        ])->assertCreated();

        $jude = Admin::where('email', 'jude@test.com')->firstOrFail();
        $this->assertTrue($jude->must_change_password);
        $this->assertTrue($jude->is_active);
        $this->assertSame('support', $jude->role);

        Mail::assertSent(AdminSecurityMail::class, fn ($mail) => $mail->hasTo('jude@test.com'));
    }

    public function test_every_action_needs_a_reason(): void
    {
        Sanctum::actingAs($this->admin('super_admin', 'owner@test.com'));
        $grace = $this->admin('finance', 'grace@test.com');

        $this->postJson('/api/admin/admins', ['name' => 'X', 'email' => 'x@test.com', 'role' => 'support'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        foreach (['deactivate', 'force-password-reset', 'reset-mfa'] as $action) {
            $this->postJson("/api/admin/admins/{$grace->id}/{$action}", [])
                ->assertStatus(422)->assertJsonValidationErrors('reason');
        }

        $this->postJson("/api/admin/admins/{$grace->id}/deactivate", ['reason' => 'Left the company'])
            ->assertOk();
        $this->assertFalse($grace->fresh()->is_active);
    }

    public function test_you_cannot_deactivate_yourself(): void
    {
        $owner = $this->admin('super_admin', 'owner@test.com');
        Sanctum::actingAs($owner);

        $this->postJson("/api/admin/admins/{$owner->id}/deactivate", ['reason' => 'Trying it'])
            ->assertStatus(422)->assertJsonValidationErrors('admin');

        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_only_super_admins_manage_admins(): void
    {
        $grace = $this->admin('finance', 'grace@test.com');

        foreach (['finance', 'compliance', 'support'] as $role) {
            Sanctum::actingAs($this->admin($role, "{$role}-actor@test.com"));

            $this->getJson('/api/admin/admins')->assertStatus(403);
            $this->postJson("/api/admin/admins/{$grace->id}/deactivate", ['reason' => 'Should be refused'])
                ->assertStatus(403);
        }
    }
}
