<?php

namespace Tests\Feature;

use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPasswordTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Reloaded after create so database defaults (is_active = true) are on
     * the model, exactly as they are for a real signed-in admin.
     */
    private function admin(string $role = 'compliance', string $email = 'mlco@test.com'): Admin
    {
        return Admin::create(['name' => 'Test ' . $role, 'email' => $email, 'password' => 'OldPassword123', 'role' => $role])->fresh();
    }

    private function sentCode(): ?string
    {
        $code = null;

        Mail::assertSent(AdminSecurityMail::class, function (AdminSecurityMail $mail) use (&$code) {
            if ($mail->code !== null) {
                $code = $mail->code;
            }
            return true;
        });

        return $code;
    }

    public function test_forgot_then_reset_with_the_emailed_code(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $admin->createToken('old-session');

        $this->postJson('/api/admin/password/forgot', ['email' => 'MLCO@Test.com'])->assertOk();
        $code = $this->sentCode();
        $this->assertNotNull($code);

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/admin/password/reset', [
            'email' => 'mlco@test.com', 'code' => $wrong,
            'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123',
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $this->postJson('/api/admin/password/reset', [
            'email' => 'mlco@test.com', 'code' => $code,
            'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123',
        ])->assertOk();

        $admin->refresh();
        $this->assertTrue(Hash::check('NewPassword123', $admin->password));
        $this->assertSame(0, $admin->tokens()->count());
    }

    public function test_unknown_email_gets_the_same_answer_and_no_email(): void
    {
        Mail::fake();

        $this->postJson('/api/admin/password/forgot', ['email' => 'nobody@test.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If that email belongs to an admin, we have sent a reset code. It expires in 15 minutes.');

        Mail::assertNothingSent();
    }

    public function test_forced_reset_blocks_sign_in_until_a_new_password_is_set(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $super = $this->admin('super_admin', 'super@test.com');

        Sanctum::actingAs($super);
        $this->postJson("/api/admin/admins/{$admin->id}/force-password-reset", ["reason" => "Suspected password leak"])->assertOk();

        $this->assertTrue($admin->fresh()->must_change_password);

        $this->postJson('/api/admin/login', ['email' => 'mlco@test.com', 'password' => 'OldPassword123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_weak_password_is_refused(): void
    {
        Mail::fake();
        $this->admin();

        $this->postJson('/api/admin/password/forgot', ['email' => 'mlco@test.com'])->assertOk();

        $this->postJson('/api/admin/password/reset', [
            'email' => 'mlco@test.com', 'code' => $this->sentCode(),
            'password' => 'short', 'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }
}