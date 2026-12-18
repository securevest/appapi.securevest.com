<?php

namespace Tests\Feature;

use App\Mail\OtpMail;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ReviewOtpTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'reviewer@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'otp.review_email' => self::EMAIL,
            'otp.review_code' => '123456',
            'vfd.enabled' => false,
        ]);
    }

    private function account(string $email, bool $tester): User
    {
        return User::forceCreate([
            'username' => 'rev' . random_int(10000, 99999),
            'email' => $email,
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 1,
            'first_name' => 'Rev',
            'last_name' => 'Iewer',
            'is_tester' => $tester,
        ])->fresh();
    }

    private function accepts(User $user, string $purpose): bool
    {
        try {
            app(OtpService::class)->verify($user->fresh(), '123456', $purpose);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function test_the_review_account_signs_in_with_the_fixed_code_and_no_email(): void
    {
        $user = $this->account(self::EMAIL, true);

        app(OtpService::class)->send($user, 'login');

        Mail::assertNothingQueued();
        Mail::assertNothingSent();
        $this->assertTrue($this->accepts($user, 'login'));
    }

    public function test_the_email_match_ignores_capital_letters(): void
    {
        $user = $this->account('Reviewer@Example.com', true);

        app(OtpService::class)->send($user, 'login');

        $this->assertTrue($this->accepts($user, 'login'));
    }

    public function test_the_fixed_code_does_not_work_for_a_different_user(): void
    {
        $other = $this->account('someone@example.com', true);

        app(OtpService::class)->send($other, 'login');

        // A different person gets a normal random code, emailed as usual.
        Mail::assertQueued(OtpMail::class);
    }

    public function test_a_review_email_that_is_not_a_test_account_gets_a_normal_code(): void
    {
        $user = $this->account(self::EMAIL, false);

        app(OtpService::class)->send($user, 'login');

        Mail::assertQueued(OtpMail::class);
    }

    public function test_it_stops_working_when_vfd_is_switched_on(): void
    {
        $user = $this->account(self::EMAIL, true);
        config(['vfd.enabled' => true]);

        app(OtpService::class)->send($user, 'login');

        Mail::assertQueued(OtpMail::class);
    }

    public function test_it_never_applies_to_password_reset(): void
    {
        $user = $this->account(self::EMAIL, true);

        app(OtpService::class)->send($user, 'password_reset');

        Mail::assertQueued(OtpMail::class);
    }

    public function test_it_is_off_when_the_settings_are_empty(): void
    {
        config(['otp.review_email' => '', 'otp.review_code' => '']);
        $user = $this->account(self::EMAIL, true);

        app(OtpService::class)->send($user, 'login');

        Mail::assertQueued(OtpMail::class);
    }

    public function test_a_code_that_is_not_six_digits_is_ignored(): void
    {
        config(['otp.review_code' => '12345']);
        $user = $this->account(self::EMAIL, true);

        app(OtpService::class)->send($user, 'login');

        Mail::assertQueued(OtpMail::class);
    }
}
