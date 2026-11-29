<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminSecurityEventsTest extends TestCase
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

    private function event(): SecurityEvent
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

        return SecurityEvent::create([
            'user_id' => $user->id,
            'type' => 'new_device_login',
            'ip_address' => '102.89.1.1',
            'description' => 'Signed in from a new device',
        ]);
    }

    public function test_compliance_reviews_an_event_with_notes(): void
    {
        $event = $this->event();
        Sanctum::actingAs($this->admin('compliance'));

        $this->getJson('/api/admin/security-events?reviewed=0')
            ->assertOk()
            ->assertJsonPath('summary.unreviewed', 1)
            ->assertJsonPath('security_events.data.0.id', $event->id);

        $this->postJson("/api/admin/security-events/{$event->id}/reviewed", [
            'notes' => 'Customer confirmed the new phone by call',
        ])->assertOk();

        $event->refresh();
        $this->assertTrue($event->reviewed);
        $this->assertSame('Customer confirmed the new phone by call', $event->review_notes);
    }

    public function test_notes_are_required_and_an_event_is_reviewed_once(): void
    {
        $event = $this->event();
        Sanctum::actingAs($this->admin('compliance'));

        $this->postJson("/api/admin/security-events/{$event->id}/reviewed", [])
            ->assertStatus(422)->assertJsonValidationErrors('notes');

        $this->postJson("/api/admin/security-events/{$event->id}/reviewed", ['notes' => 'First review'])
            ->assertOk();

        $this->postJson("/api/admin/security-events/{$event->id}/reviewed", ['notes' => 'Second review'])
            ->assertStatus(422)->assertJsonValidationErrors('notes');

        $this->assertSame('First review', $event->fresh()->review_notes);
    }

    public function test_support_cannot_see_security_events(): void
    {
        $this->event();
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/security-events')->assertStatus(403);
    }
}