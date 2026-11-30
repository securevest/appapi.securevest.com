<?php

namespace Tests\Feature;

use App\Models\BillPlan;
use App\Models\BillProvider;
use Database\Seeders\BillCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fills_the_catalog_and_can_run_again(): void
    {
        $this->seed(BillCatalogSeeder::class);
        $this->seed(BillCatalogSeeder::class);

        $this->assertSame(4, BillProvider::where('category', 'airtime')->count());
        $this->assertSame(4, BillProvider::where('category', 'data')->count());
        $this->assertSame(11, BillProvider::where('category', 'electricity')->count());
        $this->assertSame(3, BillProvider::where('category', 'cable')->count());
        $this->assertSame(37, BillPlan::where('is_active', true)->count());

        $ikeja = BillProvider::where('category', 'electricity')->where('name', 'Ikeja Electric')->firstOrFail();
        $this->assertSame(['disco_id' => 18, 'disco_name' => 'Ikeja Electric'], $ikeja->external_reference);

        $compact = BillPlan::where('name', 'DStv Compact')->firstOrFail();
        $this->assertSame('19000.00', (string) $compact->price);
        $this->assertSame(['cableplan_id' => '7'], $compact->external_reference);
    }

    public function test_existing_providers_keep_their_code_and_old_packages_are_switched_off(): void
    {
        $old = BillProvider::create(['category' => 'cable', 'name' => 'DSTV', 'code' => 'dstv', 'is_active' => true]);
        $stale = BillPlan::create(['bill_provider_id' => $old->id, 'name' => 'Old package', 'price' => 100, 'is_active' => true]);
        BillProvider::create(['category' => 'airtime', 'name' => 'MTN', 'code' => 'mtn', 'is_active' => true]);

        $this->seed(BillCatalogSeeder::class);

        $this->assertSame('dstv', $old->fresh()->code);
        $this->assertSame(['cablename' => 'DSTV'], $old->fresh()->external_reference);
        $this->assertFalse($stale->fresh()->is_active);
        $this->assertSame(['network_id' => 1], BillProvider::where('code', 'mtn')->firstOrFail()->external_reference);
        $this->assertTrue(BillProvider::where('category', 'data')->where('code', 'mtn-data')->exists());
    }
}
