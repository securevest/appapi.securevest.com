<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Mail\OtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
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
            \App\Http\Middleware\EnsureDeviceTrusted::class,
        ]));

        Mail::fake();
    }

    private function customer(?string $email = null): User
    {
        $suffix = Str::lower(Str::random(6));

        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => $email ?? "ada{$suffix}@example.com",
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);

        $user->forceFill(['status' => 'active', 'tier' => 1, 'vfd_account_number' => (string) random_int(1000000000, 9999999999)])->save();

        return $user->fresh();
    }

    /** Starts a change and returns the code that was emailed. */
    private function start(User $user, string $email): string
    {
        $this->postJson('/api/profile/email/start', ['email' => $email, 'password' => 'Password12345'])->assertOk();

        // The app lowercases emails before sending the code.
        $email = strtolower($email);
        $code = null;
        Mail::assertQueued(OtpMail::class, function (OtpMail $mail) use ($email, &$code) {
            if ($mail->hasTo($email) && $mail->purpose === 'email_change') {
                $code = $mail->code;
                return true;
            }
            return false;
        });

        return $code;
    }

    public function test_profile_shows_the_details(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);

        $this->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('profile.first_name', 'Ada')
            ->assertJsonPath('profile.email', $user->email)
            ->assertJsonPath('profile.account_number', $user->vfd_account_number)
            ->assertJsonPath('profile.can_change_email', true)
            ->assertJsonMissingPath('profile.bvn');
    }

    public function test_email_change_with_code_to_the_new_address(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);

        $code = $this->start($user, 'New.Ada@Example.com');
        $this->assertNotNull($code);

        $this->postJson('/api/profile/email/confirm', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('user.email', 'new.ada@example.com');

        $this->assertSame('new.ada@example.com', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);

        // Once a day.
        $this->getJson('/api/profile')->assertJsonPath('profile.can_change_email', false);
        $this->postJson('/api/profile/email/start', ['email' => 'third@example.com', 'password' => 'Password12345'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_wrong_password_is_refused(): void
    {
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/profile/email/start', ['email' => 'x@example.com', 'password' => 'wrong'])
            ->assertStatus(422)->assertJsonValidationErrors('password');

        Mail::assertNothingQueued();
    }

    public function test_email_already_used_is_refused(): void
    {
        $this->customer('taken@example.com');
        Sanctum::actingAs($this->customer());

        $this->postJson('/api/profile/email/start', ['email' => 'TAKEN@example.com', 'password' => 'Password12345'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_wrong_code_and_attempt_limit(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);
        $this->start($user, 'new@example.com');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/profile/email/confirm', ['code' => '000000'])->assertStatus(422);
        }

        $this->postJson('/api/profile/email/confirm', ['code' => '000000'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'Too many attempts. Please start again.');

        $this->assertNotSame('new@example.com', $user->fresh()->email);
    }
}
