<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\TransferSettingChange;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransferSettingsTest extends TestCase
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

    public function test_the_defaults_match_todays_charges(): void
    {
        $fees = app(TransferService::class);

        $this->assertSame(1015.0, $fees->fees(1000)['total']);
        $this->assertSame(10065.0, $fees->fees(10000)['total']);
    }

    public function test_finance_changes_the_fee_with_a_reason_and_it_applies_at_once(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/transfer-settings/securevest_fee', [
            'value' => 7,
            'reason' => 'New pricing approved by management',
        ])->assertOk();

        $this->assertSame(1017.0, app(TransferService::class)->fees(1000)['total']);

        $change = TransferSettingChange::firstOrFail();
        $this->assertSame('5.00', (string) $change->old_value);
        $this->assertSame('7.00', (string) $change->new_value);
        $this->assertSame('finance@test.com', $change->admin_email);
    }

    public function test_a_reason_is_required_and_the_range_is_enforced(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/transfer-settings/securevest_fee', ['value' => 7])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->putJson('/api/admin/transfer-settings/securevest_fee', ['value' => 5000, 'reason' => 'Testing the cap'])
            ->assertStatus(422)->assertJsonValidationErrors('value');
    }

    public function test_compliance_and_support_cannot_change_charges(): void
    {
        foreach (['compliance', 'support'] as $role) {
            Sanctum::actingAs($this->admin($role));

            $this->putJson('/api/admin/transfer-settings/securevest_fee', ['value' => 7, 'reason' => 'Should be refused'])
                ->assertStatus(403);
        }
    }
}