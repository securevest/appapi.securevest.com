<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PinGuard;
use App\Traits\VerifiesPin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SharedPinLockoutTest extends TestCase
{
    use RefreshDatabase;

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
        $user->forceFill(['status' => 'active', 'tier' => 1, 'pin' => Hash::make('1234'), 'pin_set_at' => now()])->save();

        return $user->fresh();
    }

    private function checker(): object
    {
        return new class {
            use VerifiesPin;

            public function run(User $user, ?string $pin): void
            {
                $this->verifyPin($user, $pin);
            }
        };
    }

    private function fails(callable $fn): string
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return $e->errors()['pin'][0];
        }
        $this->fail('Expected a PIN error.');
    }

    public function test_savings_and_transfers_share_one_lockout(): void
    {
        Cache::flush();
        $user = $this->customer();
        $guard = app(PinGuard::class);

        // Three wrong on transfers, two wrong on savings: locked.
        for ($i = 0; $i < 3; $i++) {
            $this->fails(fn () => $guard->check($user, '0000'));
        }
        $this->fails(fn () => $this->checker()->run($user, '0000'));
        $this->assertStringContainsString('Too many attempts', $this->fails(fn () => $this->checker()->run($user, '0000')));

        // Even the right PIN is refused everywhere while locked.
        $this->assertStringContainsString('Too many attempts', $this->fails(fn () => $guard->check($user, '1234')));
        $this->assertStringContainsString('Too many attempts', $this->fails(fn () => $this->checker()->run($user, '1234')));
    }

    public function test_correct_pin_passes_and_missing_pin_is_refused(): void
    {
        Cache::flush();
        $user = $this->customer();

        $this->checker()->run($user, '1234');
        $this->assertSame('Your transaction PIN is required.', $this->fails(fn () => $this->checker()->run($user, null)));
    }
}
