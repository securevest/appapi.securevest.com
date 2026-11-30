<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SettingChange;
use App\Models\SystemSwitch;
use App\Services\VfdSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * VFD on/off is controlled by super admins in the dashboard; the rest of the
 * code keeps reading config('vfd.enabled'), which the switch sets.
 */
class VfdSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.access_token' => 'test-token',
        ]);

        Cache::flush();
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function admin(string $role): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . Str::lower(Str::random(4)) . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    public function test_super_admin_switches_vfd_on_and_off(): void
    {
        SystemSwitch::whereKey('vfd')->update(['enabled' => false]);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/system/vfd', ['enabled' => true, 'reason' => 'VFD credentials received'])
            ->assertOk()
            ->assertJsonPath('vfd.enabled', true);

        $this->assertTrue(SystemSwitch::find('vfd')->enabled);
        $this->assertTrue((bool) config('vfd.enabled'));

        // What every new request, command and queued job will see.
        config(['vfd.enabled' => false]);
        app(VfdSwitch::class)->apply();
        $this->assertTrue((bool) config('vfd.enabled'));

        $this->putJson('/api/admin/system/vfd', ['enabled' => false, 'reason' => 'VFD outage, pausing'])->assertOk();
        app(VfdSwitch::class)->apply();
        $this->assertFalse((bool) config('vfd.enabled'));

        $this->assertSame(2, SettingChange::where('group', 'system')->where('key', 'vfd_enabled')->count());
    }

    public function test_cannot_switch_on_without_vfd_keys(): void
    {
        SystemSwitch::whereKey('vfd')->update(['enabled' => false]);
        config(['vfd.access_token' => '']);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/system/vfd', ['enabled' => true, 'reason' => 'Trying without keys'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('enabled');

        $this->assertFalse(SystemSwitch::find('vfd')->enabled);
    }

    public function test_a_reason_is_required_and_no_change_is_refused(): void
    {
        SystemSwitch::whereKey('vfd')->update(['enabled' => false]);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/system/vfd', ['enabled' => true, 'reason' => 'short'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->putJson('/api/admin/system/vfd', ['enabled' => false, 'reason' => 'It is already off'])->assertStatus(422)->assertJsonValidationErrors('enabled');
    }

    public function test_finance_can_see_but_not_change_it(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->getJson('/api/admin/system/vfd')->assertOk()->assertJsonStructure(['vfd' => ['enabled', 'keys_configured'], 'changes']);
        $this->putJson('/api/admin/system/vfd', ['enabled' => true, 'reason' => 'Finance should not do this'])->assertStatus(403);

        Sanctum::actingAs($this->admin('compliance'));
        $this->getJson('/api/admin/system/vfd')->assertStatus(403);
    }
}
