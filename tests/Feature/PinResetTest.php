<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Mail\OtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PinResetTest extends TestCase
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

        Mail::fake();
        Cache::flush();
    }

    private function customer(int $tier = 0): User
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

        $user->forceFill(['status' => 'active', 'tier' => $tier, 'pin' => Hash::make('1111'), 'pin_set_at' => now()])->save();

        return $user->fresh();
    }

    private function emailedCode(User $user): string
    {
        $code = null;
        Mail::assertQueued(OtpMail::class, function (OtpMail $mail) use ($user, &$code) {
            if ($mail->hasTo($user->email) && $mail->purpose === 'pin_reset') {
                $code = $mail->code;
                return true;
            }
            return false;
        });

        return $code;
    }

    public function test_unverified_account_resets_with_password_and_code(): void
    {
        $user = $this->customer(0);
        Sanctum::actingAs($user);

        $this->postJson('/api/pin/forgot/start', ['password' => 'Password12345'])->assertOk();

        $res = $this->postJson('/api/pin/forgot/verify', ['code' => $this->emailedCode($user)])
            ->assertOk()
            ->assertJsonPath('selfie_required', false);

        $this->postJson('/api/pin/forgot/reset', ['reset_token' => $res->json('reset_token'), 'new_pin' => '2468'])
            ->assertOk();

        $this->assertTrue(Hash::check('2468', $user->fresh()->pin));
    }

    public function test_verified_account_needs_the_selfie(): void
    {
        $user = $this->customer(1);
        Sanctum::actingAs($user);

        $this->postJson('/api/pin/forgot/start', ['password' => 'Password12345'])->assertOk();

        $res = $this->postJson('/api/pin/forgot/verify', ['code' => $this->emailedCode($user)])
            ->assertOk()
            ->assertJsonPath('selfie_required', true);

        $this->postJson('/api/pin/forgot/reset', ['reset_token' => $res->json('reset_token'), 'new_pin' => '2468'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('selfie');

        $this->assertTrue(Hash::check('1111', $user->fresh()->pin));
    }

    public function test_wrong_password_and_bad_token_are_refused(): void
    {
        $user = $this->customer(0);
        Sanctum::actingAs($user);

        $this->postJson('/api/pin/forgot/start', ['password' => 'wrong'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        Mail::assertNothingQueued();

        $this->postJson('/api/pin/forgot/reset', ['reset_token' => 'made-up', 'new_pin' => '2468'])
            ->assertStatus(422)->assertJsonValidationErrors('reset_token');

        $this->assertTrue(Hash::check('1111', $user->fresh()->pin));
    }

    public function test_reset_token_works_once(): void
    {
        $user = $this->customer(0);
        Sanctum::actingAs($user);

        $this->postJson('/api/pin/forgot/start', ['password' => 'Password12345'])->assertOk();
        $token = $this->postJson('/api/pin/forgot/verify', ['code' => $this->emailedCode($user)])->json('reset_token');

        $this->postJson('/api/pin/forgot/reset', ['reset_token' => $token, 'new_pin' => '2468'])->assertOk();
        $this->postJson('/api/pin/forgot/reset', ['reset_token' => $token, 'new_pin' => '1357'])->assertStatus(422);

        $this->assertTrue(Hash::check('2468', $user->fresh()->pin));
    }
}
