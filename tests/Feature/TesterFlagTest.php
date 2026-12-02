<?php

namespace Tests\Feature;

use App\Models\Tester;
use App\Models\User;
use App\Services\TesterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TesterFlagTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, string $username): User
    {
        return User::create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => $username,
            'email' => $email,
            'password' => 'Password123!',
        ]);
    }

    private function service(): TesterService
    {
        return app(TesterService::class);
    }

    public function test_flags_a_listed_email_when_it_registers_while_vfd_is_off(): void
    {
        config(['vfd.enabled' => false]);
        $this->service()->add('Boss@Example.com');

        $user = $this->makeUser('boss@example.com', 'boss1');

        $this->assertTrue($user->fresh()->is_tester);
        $this->assertTrue($user->fresh()->inTestMode());
    }

    public function test_does_not_flag_an_email_that_is_not_listed(): void
    {
        config(['vfd.enabled' => false]);

        $this->assertFalse($this->makeUser('real@example.com', 'real1')->fresh()->is_tester);
    }

    public function test_never_flags_while_vfd_is_on(): void
    {
        config(['vfd.enabled' => false]);
        $this->service()->add('late@example.com');
        config(['vfd.enabled' => true]);

        $this->assertFalse($this->makeUser('late@example.com', 'late1')->fresh()->is_tester);
    }

    public function test_flags_an_account_that_registered_before_it_was_listed(): void
    {
        config(['vfd.enabled' => false]);
        $user = $this->makeUser('early@example.com', 'early1');
        $this->assertFalse($user->fresh()->is_tester);

        $this->service()->add('early@example.com');

        $this->assertTrue($user->fresh()->is_tester);
    }

    public function test_test_mode_ends_when_vfd_is_switched_on(): void
    {
        config(['vfd.enabled' => false]);
        $this->service()->add('x@example.com');
        $user = $this->makeUser('x@example.com', 'x1');

        config(['vfd.enabled' => true]);

        $this->assertFalse($user->fresh()->inTestMode());
    }

    public function test_stores_emails_once_in_lowercase(): void
    {
        $this->service()->add('A@B.com');
        $this->service()->add(' a@b.COM ');

        $this->assertSame(1, Tester::count());
        $this->assertSame('a@b.com', Tester::first()->email);
    }
}
