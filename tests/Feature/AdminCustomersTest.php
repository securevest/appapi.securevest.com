<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminCustomersTest extends TestCase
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

        $user->forceFill($attrs + [
            'tier' => 1,
            'status' => 'active',
            'risk_level' => 'high',
            'risk_score' => 80,
        ])->save();

        return $user->fresh();
    }

    public function test_support_does_not_see_risk_or_aml_alerts(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($this->admin('support'));

        $show = $this->getJson("/api/admin/users/{$user->id}")->assertOk();
        $this->assertArrayNotHasKey('risk_level', $show->json('user'));
        $this->assertArrayNotHasKey('aml_alerts', $show->json());

        $list = $this->getJson('/api/admin/users')->assertOk();
        $this->assertArrayNotHasKey('risk_level', $list->json('data.0'));
    }

    public function test_compliance_sees_risk_and_aml_alerts(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($this->admin('compliance'));

        $this->getJson("/api/admin/users/{$user->id}")
            ->assertOk()
            ->assertJsonPath('user.risk_level', 'high')
            ->assertJsonPath('user.effective_risk_level', 'high')
            ->assertJsonStructure(['aml_alerts']);
    }

    public function test_support_can_suspend_but_not_deactivate(): void
    {
        $user = $this->customer(['status' => 'active']);
        Sanctum::actingAs($this->admin('support'));

        $this->postJson("/api/admin/users/{$user->id}/suspend", ['reason' => 'Customer reported a stolen phone'])
            ->assertOk();
        $this->assertSame('suspended', $user->fresh()->status);

        $this->postJson("/api/admin/users/{$user->id}/deactivate", ['reason' => 'Should be refused'])
            ->assertStatus(403);
    }

    public function test_a_deactivated_account_cannot_be_suspended(): void
    {
        $user = $this->customer(['status' => 'deactivated']);
        Sanctum::actingAs($this->admin('support'));

        $this->postJson("/api/admin/users/{$user->id}/suspend", ['reason' => 'Trying to change it'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->assertSame('deactivated', $user->fresh()->status);
    }
}