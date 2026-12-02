<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use App\Services\TesterService;
use App\Services\VfdSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VfdSwitchTesterGuardTest extends TestCase
{
    use RefreshDatabase;

    private function turnOn(): void
    {
        app(VfdSwitch::class)->set(true, new Admin(['name' => 'A', 'email' => 'a@example.com']), 'Going live with VFD', Request::create('/'));
    }

    public function test_vfd_cannot_be_turned_on_while_a_test_account_is_open(): void
    {
        config(['vfd.enabled' => false]);
        app(TesterService::class)->add('t@example.com');
        User::create(['first_name' => 'T', 'last_name' => 'U', 'username' => 't1', 'email' => 't@example.com', 'password' => 'Password123!']);

        try {
            $this->turnOn();
            $this->fail('Expected the switch to refuse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('End testing first', $e->errors()['enabled'][0]);
        }
    }

    public function test_a_listed_email_that_never_signed_up_does_not_block(): void
    {
        config(['vfd.enabled' => false]);
        app(TesterService::class)->add('nobody@example.com');

        try {
            $this->turnOn();
            $this->fail('Expected a refusal for the missing VFD keys.');
        } catch (ValidationException $e) {
            // Refused for the keys, not for testers.
            $this->assertStringNotContainsString('test account', $e->errors()['enabled'][0]);
        }
    }

    public function test_status_reports_the_open_test_accounts(): void
    {
        config(['vfd.enabled' => false]);
        app(TesterService::class)->add('t@example.com');
        User::create(['first_name' => 'T', 'last_name' => 'U', 'username' => 't1', 'email' => 't@example.com', 'password' => 'Password123!']);

        $this->assertSame(1, app(VfdSwitch::class)->status()['test_accounts']);
    }
}
