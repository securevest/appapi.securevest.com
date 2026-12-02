<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SettingChange;
use App\Models\SystemSwitch;
use App\Services\CardsSwitch;
use App\Services\VfdSwitch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cards on/off is controlled by super admins in the dashboard; the rest of
 * the code keeps reading config('cards.enabled'), which the switch sets.
 */
class CardsSwitchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cards.swychr.base_url' => 'https://swychr.test',
            'cards.swychr.email' => 'ops@test.com',
            'cards.swychr.password' => 'secret',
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

    public function test_super_admin_switches_cards_on_and_off(): void
    {
        SystemSwitch::whereKey('cards')->update(['enabled' => false]);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/system/cards', ['enabled' => true, 'reason' => 'Swychr account is funded'])
            ->assertOk()
            ->assertJsonPath('cards.enabled', true);

        $this->assertTrue(SystemSwitch::find('cards')->enabled);
        $this->assertTrue((bool) config('cards.enabled'));

        // What every new request, command and queued job will see.
        config(['cards.enabled' => false]);
        app(VfdSwitch::class)->apply();
        $this->assertTrue((bool) config('cards.enabled'));

        $this->putJson('/api/admin/system/cards', ['enabled' => false, 'reason' => 'Swychr outage, pausing'])->assertOk();
        app(CardsSwitch::class)->apply();
        $this->assertFalse((bool) config('cards.enabled'));

        $this->assertSame(2, SettingChange::where('group', 'system')->where('key', 'cards_enabled')->count());
    }

    public function test_cannot_switch_on_without_the_swychr_login(): void
    {
        SystemSwitch::whereKey('cards')->update(['enabled' => false]);
        config(['cards.swychr.password' => '']);
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/system/cards', ['enabled' => true, 'reason' => 'Trying without the login'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('enabled');

        $this->assertFalse(SystemSwitch::find('cards')->enabled);
    }

    public function test_finance_can_see_but_not_change_the_switch(): void
    {
        Sanctum::actingAs($this->admin('finance'));

        $this->getJson('/api/admin/system/cards')->assertOk()->assertJsonStructure(['cards' => ['enabled', 'swychr_configured'], 'changes']);
        $this->putJson('/api/admin/system/cards', ['enabled' => true, 'reason' => 'Finance should not do this'])->assertForbidden();
    }

    public function test_a_reason_is_required(): void
    {
        Sanctum::actingAs($this->admin('super_admin'));

        $this->putJson('/api/admin/system/cards', ['enabled' => true, 'reason' => 'short'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');
    }
}
