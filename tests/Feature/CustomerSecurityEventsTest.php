<?php

namespace Tests\Feature;

use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\PinGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustomerSecurityEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutMiddleware(); // app-origin check and rate limits are not what is tested here
    }

    private function customer(array $attrs = []): User
    {
        $suffix = Str::lower(Str::random(6));

        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '080' . random_int(10000000, 99999999),
            'password' => 'Password12345',
        ]);

        $user->forceFill($attrs + ['status' => 'active', 'tier' => 1])->save();

        return $user->fresh();
    }

    private function login(string $identifier, string $password)
    {
        return $this->postJson('/api/auth/login', [
            'identifier' => $identifier,
            'password' => $password,
            'device_id' => 'test-device',
            'device_model' => 'Test phone',
            'platform' => 'android',
        ]);
    }

    public function test_five_wrong_passwords_block_sign_in_and_raise_one_event(): void
    {
        $user = $this->customer();

        for ($i = 1; $i <= 4; $i++) {
            $this->login($user->email, 'wrong-password')
                ->assertStatus(422)
                ->assertJsonPath('errors.identifier.0', 'Incorrect email/username or password.');
        }

        $this->login($user->email, 'wrong-password')->assertStatus(422);

        // Blocked now, even with the right password and with the username instead.
        $res = $this->login($user->username, 'Password12345')->assertStatus(422);
        $this->assertStringStartsWith('Too many incorrect attempts', $res->json('errors.identifier.0'));

        $this->assertSame(1, SecurityEvent::where('user_id', $user->id)->where('type', 'login_locked')->count());
    }

    public function test_unknown_emails_get_the_same_block(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->login('nobody@example.com', 'wrong-password')->assertStatus(422);
        }

        $res = $this->login('nobody@example.com', 'wrong-password')->assertStatus(422);
        $this->assertStringStartsWith('Too many incorrect attempts', $res->json('errors.identifier.0'));
        $this->assertSame(0, SecurityEvent::count());
    }

    public function test_correct_password_on_a_deactivated_account_raises_an_event(): void
    {
        $user = $this->customer(['status' => 'deactivated']);

        $this->login($user->email, 'Password12345')->assertStatus(422);

        $this->assertTrue(SecurityEvent::where('user_id', $user->id)->where('type', 'blocked_account_login')->exists());
    }

    public function test_five_wrong_pins_raise_a_pin_locked_event(): void
    {
        $user = $this->customer();
        $user->forceFill(['pin' => '1234'])->save();
        $user = $user->fresh();
        $guard = app(PinGuard::class);

        for ($i = 1; $i <= 5; $i++) {
            try {
                $guard->check($user, '9999');
                $this->fail('A wrong PIN was accepted.');
            } catch (ValidationException) {
                // expected
            }
        }

        $this->assertSame(1, SecurityEvent::where('user_id', $user->id)->where('type', 'pin_locked')->count());

        // Locked: even the right PIN is refused for now.
        $this->expectException(ValidationException::class);
        $guard->check($user, '1234');
    }
}