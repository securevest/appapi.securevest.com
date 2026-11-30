<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\KycAddressSubmission;
use App\Models\KycVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tier 3: customer sends address + proof; compliance approves (VFD
 * client/update, faked) or rejects with a reason.
 */
class KycAddressReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.kyc_url' => 'https://vfd-kyc.test',
            'vfd.access_token' => 'test-token',
            'kyc.documents_disk' => 'kyc-docs-test',
            'filesystems.disks.kyc-docs-test' => ['driver' => 'local', 'root' => storage_path('framework/testing/kyc-docs')],
        ]);

        Storage::fake('kyc-docs-test');
        Cache::flush();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    private function tier2Customer(): User
    {
        $suffix = Str::lower(Str::random(6));

        $user = User::create([
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'username' => 'ada' . $suffix,
            'email' => "ada{$suffix}@example.com",
            'phone_number' => '0803' . random_int(1000000, 9999999),
            'password' => 'Password12345',
        ]);

        $user->forceFill([
            'status' => 'active',
            'tier' => 2,
            'date_of_birth' => '1990-05-14',
            'bvn_verified_at' => now(),
            'nin' => '12345678901',
            'nin_verified_at' => now(),
            'vfd_account_number' => '100' . random_int(1000000, 9999999),
            'vfd_account_name' => 'Ada Okafor',
        ])->save();

        return $user->fresh();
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

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'address_line' => '12 Oba Adesida Road',
            'city' => 'Akure',
            'state' => 'Ondo',
            'document_type' => 'utility_bill',
            'document_date' => now()->subDays(20)->format('Y-m-d'),
            'document' => UploadedFile::fake()->image('bill.jpg', 800, 1000),
        ], $overrides);
    }

    private function submit(User $user): KycAddressSubmission
    {
        Sanctum::actingAs($user);
        $this->post('/api/kyc/verify-address', $this->payload(), ['Accept' => 'application/json'])->assertStatus(202);

        return KycAddressSubmission::where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    public function test_customer_submits_address_and_waits_for_review(): void
    {
        $user = $this->tier2Customer();
        $submission = $this->submit($user);

        $this->assertSame('pending', $submission->status);
        Storage::disk('kyc-docs-test')->assertExists($submission->document_path);
        $this->assertStringStartsWith("kyc-address/{$user->id}/", $submission->document_path);

        $this->getJson('/api/kyc/status')
            ->assertOk()
            ->assertJson(['tier' => 2, 'next_step' => 'address', 'address_review' => ['status' => 'pending']]);

        // The file location never leaves the server.
        $this->assertArrayNotHasKey('document_path', $submission->toArray());
    }

    public function test_a_second_submission_while_one_is_pending_is_refused(): void
    {
        $user = $this->tier2Customer();
        $this->submit($user);

        $this->post('/api/kyc/verify-address', $this->payload(), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('document');

        $this->assertSame(1, KycAddressSubmission::where('user_id', $user->id)->count());
    }

    public function test_tier_1_customer_cannot_submit(): void
    {
        $user = $this->tier2Customer();
        $user->forceFill(['nin_verified_at' => null, 'tier' => 1])->save();
        Sanctum::actingAs($user->fresh());

        $this->post('/api/kyc/verify-address', $this->payload(), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('address_line');
    }

    public function test_old_documents_and_wrong_files_are_refused(): void
    {
        Sanctum::actingAs($this->tier2Customer());

        $this->post('/api/kyc/verify-address', $this->payload(['document_date' => now()->subMonths(4)->format('Y-m-d')]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('document_date');

        $this->post('/api/kyc/verify-address', $this->payload(['document' => UploadedFile::fake()->create('bill.exe', 100, 'application/octet-stream')]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('document');

        $this->post('/api/kyc/verify-address', $this->payload(['state' => 'Atlantis']), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('state');
    }

    public function test_compliance_approves_and_customer_moves_to_tier_3(): void
    {
        Http::fake(['vfd.test/wallet/client/update' => Http::response(['status' => '00', 'message' => 'Client updated'])]);

        $user = $this->tier2Customer();
        $submission = $this->submit($user);

        Sanctum::actingAs($this->admin('compliance'));

        $this->getJson('/api/admin/kyc-reviews')->assertOk()->assertJsonPath('submissions.data.0.id', $submission->id);
        $this->get("/api/admin/kyc-reviews/{$submission->id}/document")->assertOk();

        $this->postJson("/api/admin/kyc-reviews/{$submission->id}/approve", ['notes' => 'Name and address match the bill'])
            ->assertOk();

        $user->refresh();
        $this->assertSame(3, (int) $user->tier);
        $this->assertNotNull($user->address_verified_at);
        $this->assertSame('12 Oba Adesida Road', $user->address_line);
        $this->assertSame('approved', $submission->fresh()->status);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/client/update')
            && $r['accountNo'] === $user->vfd_account_number
            && $r['nin'] === '12345678901'
            && $r['address'] === '12 Oba Adesida Road, Akure, Ondo');

        $this->assertTrue(KycVerification::where('user_id', $user->id)->where('step', 'address_review')->where('outcome', 'passed')->exists());

        // Opening the document is audited.
        $this->assertTrue(AdminAuditLog::where('action', 'GET api/admin/kyc-reviews/{submission}/document')->exists());

        // Approving twice does nothing.
        $this->postJson("/api/admin/kyc-reviews/{$submission->id}/approve")->assertStatus(422);
    }

    public function test_failed_vfd_upgrade_keeps_the_submission_pending(): void
    {
        Http::fake(['vfd.test/wallet/client/update' => Http::response(['status' => '99', 'message' => 'Address rejected'])]);

        $user = $this->tier2Customer();
        $submission = $this->submit($user);

        Sanctum::actingAs($this->admin('compliance'));

        $this->postJson("/api/admin/kyc-reviews/{$submission->id}/approve")->assertStatus(502);

        $this->assertSame('pending', $submission->fresh()->status);
        $this->assertNotNull($submission->fresh()->vfd_upgrade_error);
        $this->assertSame(2, (int) $user->fresh()->tier);
    }

    public function test_approval_is_blocked_while_vfd_is_off(): void
    {
        $user = $this->tier2Customer();
        $submission = $this->submit($user);

        config(['vfd.enabled' => false]);
        Http::fake();
        Sanctum::actingAs($this->admin('compliance'));

        $this->postJson("/api/admin/kyc-reviews/{$submission->id}/approve")->assertStatus(503);

        Http::assertNothingSent();
        $this->assertSame('pending', $submission->fresh()->status);
    }

    public function test_rejection_reason_reaches_the_customer_who_can_send_again(): void
    {
        $user = $this->tier2Customer();
        $submission = $this->submit($user);

        Sanctum::actingAs($this->admin('compliance'));

        $this->postJson("/api/admin/kyc-reviews/{$submission->id}/reject", ['reason' => 'short'])->assertStatus(422);
        $this->postJson("/api/admin/kyc-reviews/{$submission->id}/reject", ['reason' => 'The bill is older than three months.'])->assertOk();

        Sanctum::actingAs($user);

        $this->getJson('/api/kyc/status')
            ->assertOk()
            ->assertJson(['tier' => 2, 'address_review' => ['status' => 'rejected', 'rejection_reason' => 'The bill is older than three months.']]);

        $this->post('/api/kyc/verify-address', $this->payload(), ['Accept' => 'application/json'])->assertStatus(202);
        $this->assertSame(2, KycAddressSubmission::where('user_id', $user->id)->count());
    }

    public function test_only_compliance_and_super_admin_can_review(): void
    {
        $submission = $this->submit($this->tier2Customer());

        foreach (['support', 'finance'] as $role) {
            Sanctum::actingAs($this->admin($role));

            $this->getJson('/api/admin/kyc-reviews')->assertStatus(403);
            $this->get("/api/admin/kyc-reviews/{$submission->id}/document", ['Accept' => 'application/json'])->assertStatus(403);
            $this->postJson("/api/admin/kyc-reviews/{$submission->id}/reject", ['reason' => 'Not allowed to do this'])->assertStatus(403);
        }

        $this->assertSame('pending', $submission->fresh()->status);
    }
}
