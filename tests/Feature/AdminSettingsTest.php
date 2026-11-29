<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SettingChange;
use App\Services\SavingsSettingsService;
use App\Services\TransferService;
use Database\Seeders\SavingsSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SavingsSettingsSeeder::class);
    }

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    public function test_the_transfer_defaults_match_todays_charges(): void
    {
        $fees = app(TransferService::class);

        $this->assertSame(1015.0, $fees->fees(1000)['total']);
        $this->assertSame(10065.0, $fees->fees(10000)['total']);
    }

    public function test_finance_sees_every_group(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonStructure(['groups' => ['savings', 'transfers', 'cards', 'referrals'], 'changes'])
            ->assertJsonPath('groups.transfers.0.key', 'securevest_fee');
    }

    public function test_a_transfer_fee_change_applies_at_once_and_is_recorded(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/settings/transfers/securevest_fee', [
            'value' => 7,
            'reason' => 'New pricing approved by management',
        ])->assertOk();

        $this->assertSame(1017.0, app(TransferService::class)->fees(1000)['total']);

        $change = SettingChange::firstOrFail();
        $this->assertSame('transfers', $change->group);
        $this->assertSame('5.00', (string) $change->old_value);
        $this->assertSame('7.00', (string) $change->new_value);
        $this->assertSame('finance@test.com', $change->admin_email);
    }

    public function test_a_savings_rate_change_clears_the_cache(): void
    {
        Sanctum::actingAs($this->admin('finance'));
        $service = app(SavingsSettingsService::class);

        $this->assertSame(15.0, $service->get('fixed_tier_1_rate')); // now cached

        $this->putJson('/api/admin/settings/savings/fixed_tier_1_rate', [
            'value' => 16.5,
            'reason' => 'Rate review, November',
        ])->assertOk();

        $this->assertSame(16.5, $service->get('fixed_tier_1_rate'));
        $this->assertSame('savings', SettingChange::firstOrFail()->group);
    }

    public function test_reason_range_and_whole_numbers_are_enforced(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->putJson('/api/admin/settings/savings/fixed_tier_1_rate', ['value' => 16])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->putJson('/api/admin/settings/savings/fixed_tier_1_rate', ['value' => 150, 'reason' => 'Typo test'])
            ->assertStatus(422)->assertJsonValidationErrors('value');

        $this->putJson('/api/admin/settings/savings/fixed_min_amount', ['value' => 5000.5, 'reason' => 'Fraction test'])
            ->assertStatus(422)->assertJsonValidationErrors('value');

        $this->putJson('/api/admin/settings/savings/not_a_setting', ['value' => 1, 'reason' => 'Unknown key'])
            ->assertStatus(404);

        $this->assertSame(0, SettingChange::count());
    }

    public function test_compliance_and_support_cannot_change_settings(): void
    {
        foreach (['compliance', 'support'] as $role) {
            Sanctum::actingAs($this->admin($role));

            $this->putJson('/api/admin/settings/transfers/securevest_fee', ['value' => 7, 'reason' => 'Should be refused'])
                ->assertStatus(403);
        }
    }
}