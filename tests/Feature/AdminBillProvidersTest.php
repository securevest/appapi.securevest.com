<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\BillPlan;
use App\Models\BillProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminBillProvidersTest extends TestCase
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

    public function test_finance_sets_what_mostcheapest_needs_for_a_disco(): void
    {
        Sanctum::actingAs($this->admin('finance'));
        $disco = BillProvider::create(['category' => 'electricity', 'name' => 'Ikeja Electric', 'code' => 'ikeja', 'is_active' => true]);

        $this->putJson("/api/admin/bill-providers/{$disco->id}", ['external_reference' => ['disco_id' => '1']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('external_reference.disco_name');

        $this->putJson("/api/admin/bill-providers/{$disco->id}", ['external_reference' => ['disco_id' => '1', 'disco_name' => 'ikeja-electric', 'junk' => 'x']])
            ->assertOk();

        $this->assertSame(['disco_id' => 1, 'disco_name' => 'ikeja-electric'], $disco->fresh()->external_reference);
    }

    public function test_cable_packages_carry_their_plan_id_and_price(): void
    {
        Sanctum::actingAs($this->admin('finance'));
        $dstv = BillProvider::create(['category' => 'cable', 'name' => 'DSTV', 'code' => 'dstv', 'external_reference' => ['cablename' => 'DSTV'], 'is_active' => true]);

        $this->postJson("/api/admin/bill-providers/{$dstv->id}/plans", ['name' => 'Compact', 'price' => 15700, 'cableplan_id' => '7'])
            ->assertCreated();

        $plan = BillPlan::firstOrFail();
        $this->assertSame(['cableplan_id' => '7'], $plan->external_reference);

        $this->putJson("/api/admin/bill-plans/{$plan->id}", ['price' => 16000, 'is_active' => false])->assertOk();
        $this->assertSame('16000.00', (string) $plan->fresh()->price);
    }

    public function test_data_networks_have_no_packages_here(): void
    {
        Sanctum::actingAs($this->admin('finance'));
        $mtn = BillProvider::create(['category' => 'data', 'name' => 'MTN', 'code' => 'mtn-data', 'external_reference' => ['network' => 'MTN'], 'is_active' => true]);

        $this->postJson("/api/admin/bill-providers/{$mtn->id}/plans", ['name' => '1GB', 'price' => 300, 'cableplan_id' => '1'])
            ->assertStatus(422);
    }

    public function test_support_cannot_change_the_catalog(): void
    {
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/bill-providers')->assertStatus(403);
    }
}
