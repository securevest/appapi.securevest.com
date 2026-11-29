<?php

namespace Tests\Feature;

use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use App\Services\AdminMfa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminMfaTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $role = 'finance', string $email = 'cfo@test.com'): Admin
    {
        return Admin::create(['name' => 'Test ' . $role, 'email' => $email, 'password' => 'Password12345', 'role' => $role])->fresh();
    }

    /** Enrols the admin directly; returns [secret, backupCodes]. */
    private function enrol(Admin $admin): array
    {
        $secret = (new Google2FA())->generateSecretKey(32);
        $admin->forceFill(['totp_secret' => $secret, 'totp_enabled_at' => now()])->save();
        $codes = app(AdminMfa::class)->issueBackupCodes($admin->fresh());

        return [$secret, $codes];
    }

    private function login(string $email = 'cfo@test.com'): array
    {
        return $this->postJson('/api/admin/login', ['email' => $email, 'password' => 'Password12345'])->assertOk()->json();
    }

    public function test_first_sign_in_sets_up_the_authenticator_and_returns_backup_codes(): void
    {
        Mail::fake();
        $admin = $this->admin();

        $step1 = $this->login();
        $this->assertSame('email', $step1['method']);

        $emailCode = null;
        Mail::assertSent(AdminSecurityMail::class, function (AdminSecurityMail $m) use (&$emailCode) {
            $emailCode ??= $m->code;
            return true;
        });

        $step2 = $this->postJson('/api/admin/login/verify', ['mfa_token' => $step1['mfa_token'], 'code' => $emailCode])
            ->assertOk()
            ->assertJsonPath('setup_required', true)
            ->json();

        $this->assertStringStartsWith('otpauth://totp/', $step2['otpauth_uri']);

        $totp = (new Google2FA())->getCurrentOtp($step2['secret']);

        $this->postJson('/api/admin/login/totp-setup', ['setup_token' => $step2['setup_token'], 'code' => $totp])
            ->assertOk()
            ->assertJsonStructure(['token', 'admin', 'backup_codes'])
            ->assertJsonCount(10, 'backup_codes');

        $this->assertNotNull($admin->fresh()->totp_enabled_at);
    }

    public function test_enrolled_admin_uses_the_authenticator_and_a_code_cannot_be_reused(): void
    {
        Mail::fake();
        $admin = $this->admin();
        [$secret] = $this->enrol($admin);

        $step1 = $this->login();
        $this->assertSame('totp', $step1['method']);
        Mail::assertNothingSent(); // no email code for enrolled admins

        $code = (new Google2FA())->getCurrentOtp($secret);

        $this->postJson('/api/admin/login/verify', ['mfa_token' => $step1['mfa_token'], 'code' => $code])
            ->assertOk()
            ->assertJsonStructure(['token']);

        $again = $this->login();

        $this->postJson('/api/admin/login/verify', ['mfa_token' => $again['mfa_token'], 'code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    public function test_a_backup_code_works_once(): void
    {
        Mail::fake();
        $admin = $this->admin();
        [, $codes] = $this->enrol($admin);

        $first = $this->login();
        $this->postJson('/api/admin/login/verify', ['mfa_token' => $first['mfa_token'], 'code' => strtolower($codes[0])])
            ->assertOk()
            ->assertJsonPath('backup_codes_remaining', 9);

        $second = $this->login();
        $this->postJson('/api/admin/login/verify', ['mfa_token' => $second['mfa_token'], 'code' => $codes[0]])
            ->assertStatus(422);
    }

    public function test_super_admin_can_reset_an_authenticator(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->enrol($admin);
        $super = $this->admin('super_admin', 'super@test.com');

        Sanctum::actingAs($super);
        $this->postJson("/api/admin/admins/{$admin->id}/reset-mfa", ["reason" => "Lost their phone"])->assertOk();

        $admin->refresh();
        $this->assertNull($admin->totp_enabled_at);
        $this->assertNull($admin->totp_secret);
    }
}