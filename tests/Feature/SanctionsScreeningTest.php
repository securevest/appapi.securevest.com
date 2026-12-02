<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\SanctionsScreening;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SanctionsScreeningTest extends TestCase
{
    use RefreshDatabase;

    private array $headers = ['X-Client-Platform' => 'android', 'X-App-Secret' => 'test-secret', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.mobile_app_secret' => 'test-secret',
            'screening.enforce' => true,
            'screening.alert_email' => 'mlco@test.com',
        ]);
    }

    private function customer(array $overrides = []): User
    {
        return User::forceCreate($overrides + [
            'username' => 'screen' . random_int(1000, 9999),
            'email' => 'screen' . random_int(1000, 9999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 1,
            'first_name' => 'Ada',
            'last_name' => 'Obi',
            'bvn_verified_at' => now(),
        ])->fresh();
    }

    private function admin(string $role = 'compliance'): Admin
    {
        return Admin::create([
            'name' => 'Test ' . $role,
            'email' => $role . '@test.com',
            'password' => 'Password12345',
            'role' => $role,
        ])->fresh();
    }

    private function allLists(): array
    {
        return array_keys(config('screening.lists'));
    }

    public function test_a_pending_tier_3_customer_cannot_move_money(): void
    {
        $user = $this->customer(['tier' => 3]);
        $this->assertSame('pending', $user->screening_status);

        Sanctum::actingAs($user);

        $this->withHeaders($this->headers + ['Idempotency-Key' => (string) str()->uuid()])
            ->postJson('/api/savings', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'screening_pending');
    }

    public function test_a_pending_tier_1_customer_is_not_held_for_screening(): void
    {
        $user = $this->customer(['tier' => 1]);
        $this->assertSame('pending', $user->screening_status);

        Sanctum::actingAs($user);

        $response = $this->withHeaders($this->headers + ['Idempotency-Key' => (string) str()->uuid()])
            ->postJson('/api/savings', []);

        $this->assertNotSame('screening_pending', $response->json('code'));
    }

    public function test_only_tier_3_customers_appear_in_the_screening_queue(): void
    {
        $this->customer(['tier' => 1, 'username' => 'tierone', 'email' => 'tierone@example.com']);
        $this->customer(['tier' => 3, 'username' => 'tierthree', 'email' => 'tierthree@example.com']);
        Sanctum::actingAs($this->admin());

        $response = $this->getJson('/api/admin/screening/queue')->assertOk();

        $names = collect($response->json('data'))->pluck('username')->all();
        $this->assertContains('tierthree', $names);
        $this->assertNotContains('tierone', $names);
    }

    public function test_compliance_clears_a_customer_and_a_permanent_record_is_kept(): void
    {
        Mail::fake();
        $user = $this->customer();
        Sanctum::actingAs($this->admin());

        $this->postJson("/api/admin/screening/users/{$user->id}", [
            'outcome' => 'clear',
            'decision' => 'approved',
            'lists_checked' => $this->allLists(),
        ])->assertOk();

        $this->assertSame('cleared', $user->fresh()->screening_status);

        $record = SanctionsScreening::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('pending', $record->previous_status);
        $this->assertSame('Ada', $record->customer_snapshot['first_name']);
        Mail::assertNothingSent();

        $this->expectException(\LogicException::class);
        $record->update(['notes' => 'changed']);
    }

    public function test_decision_rules_are_enforced(): void
    {
        Mail::fake();
        $user = $this->customer();
        Sanctum::actingAs($this->admin());

        // Every list must be ticked.
        $this->postJson("/api/admin/screening/users/{$user->id}", [
            'outcome' => 'clear', 'decision' => 'approved', 'lists_checked' => ['un'],
        ])->assertStatus(422)->assertJsonValidationErrors('lists_checked');

        // A possible match needs a note.
        $this->postJson("/api/admin/screening/users/{$user->id}", [
            'outcome' => 'potential_match', 'decision' => 'approved', 'lists_checked' => $this->allLists(),
        ])->assertStatus(422)->assertJsonValidationErrors('notes');

        // A confirmed match can't be approved.
        $this->postJson("/api/admin/screening/users/{$user->id}", [
            'outcome' => 'confirmed_match', 'decision' => 'approved', 'lists_checked' => $this->allLists(), 'notes' => 'x',
        ])->assertStatus(422)->assertJsonValidationErrors('decision');

        // A confirmed match, rejected with a note, is accepted and alerts compliance.
        $this->postJson("/api/admin/screening/users/{$user->id}", [
            'outcome' => 'confirmed_match', 'decision' => 'rejected', 'lists_checked' => $this->allLists(),
            'notes' => 'Name and date of birth match the UN list entry.',
        ])->assertOk();

        $this->assertSame('rejected', $user->fresh()->screening_status);
        Mail::assertSent(\App\Mail\AdminSecurityMail::class);
    }

    public function test_support_cannot_screen_customers(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($this->admin('support'));

        $this->getJson('/api/admin/screening/queue')->assertStatus(403);
        $this->postJson("/api/admin/screening/users/{$user->id}", [
            'outcome' => 'clear', 'decision' => 'approved', 'lists_checked' => $this->allLists(),
        ])->assertStatus(403);
    }
}