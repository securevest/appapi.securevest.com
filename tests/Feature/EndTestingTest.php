<?php

namespace Tests\Feature;

use App\Models\Tester;
use App\Models\User;
use App\Services\TesterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EndTestingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email, string $username): User
    {
        return User::create([
            'first_name' => 'T', 'last_name' => 'U', 'username' => $username,
            'email' => $email, 'password' => 'Password123!',
        ]);
    }

    public function test_ending_testing_closes_test_accounts_only(): void
    {
        config(['vfd.enabled' => false]);
        $service = app(TesterService::class);
        $service->add('t@example.com');

        $tester = $this->user('t@example.com', 't1');
        $tester->forceFill(['vfd_account_number' => '9900000001', 'ngn_balance' => 5000])->save();
        $tester->createToken('phone');
        $real = $this->user('real@example.com', 'real1');

        $this->assertSame(1, $service->openCount());

        $closed = $service->endTesting('Going live with VFD');

        $this->assertSame(1, $closed);
        $this->assertSame(0, $service->openCount());
        $this->assertSame(0, Tester::count());

        // The real customer is untouched.
        $this->assertNotNull(User::find($real->id));

        // The tester account is closed, signed out and out of the normal queries.
        $this->assertNull(User::find($tester->id));
        $gone = User::withTrashed()->find($tester->id);
        $this->assertSame('deactivated', $gone->status);
        $this->assertNull($gone->vfd_account_number);
        $this->assertNotSame('t@example.com', $gone->email);
        $this->assertSame(0, $gone->tokens()->count());
    }

    public function test_a_closed_tester_can_sign_up_again_with_the_same_email(): void
    {
        config(['vfd.enabled' => false]);
        $service = app(TesterService::class);
        $service->add('t@example.com');
        $this->user('t@example.com', 't1');

        $service->endTesting('Going live with VFD');

        $again = $this->user('t@example.com', 't1');

        $this->assertFalse($again->fresh()->is_tester);
    }
}
