<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    private function customer(): User
    {
        $suffix = Str::lower(Str::random(6));

        return User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '080' . random_int(10000000, 99999999),
            'password' => 'Password12345',
        ])->fresh();
    }

    public function test_opening_a_screening_case_is_recorded(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($this->admin('compliance'));

        $this->getJson("/api/admin/screening/users/{$user->id}");

        $log = AdminAuditLog::where('action', 'GET api/admin/screening/users/{user}')->first();
        $this->assertNotNull($log);
        $this->assertSame($user->id, (int) $log->target_id);
        $this->assertSame('compliance@test.com', $log->admin_email);
    }

    public function test_a_customer_search_is_recorded_with_the_search_term(): void
    {
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/users?search=08012345678')->assertOk();

        $log = AdminAuditLog::where('action', 'GET api/admin/users')->firstOrFail();
        $this->assertSame('08012345678', $log->metadata['input']['search']);
    }

    public function test_secrets_are_never_stored(): void
    {
        Sanctum::actingAs($this->admin('support'));

        $this->postJson('/api/admin/password/change', [
            'current_password' => 'Password12345',
            'password' => 'NewPassword12345*',
            'password_confirmation' => 'NewPassword12345*',
            'code' => '123456',
        ]);

        $log = AdminAuditLog::where('action', 'POST api/admin/password/change')->firstOrFail();
        $input = $log->metadata['input'];

        foreach (['current_password', 'password', 'password_confirmation', 'code'] as $field) {
            $this->assertArrayNotHasKey($field, $input);
        }
    }
}