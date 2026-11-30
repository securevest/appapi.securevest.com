<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\KycVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tier 2: VFD NIN lookup (faked), name and date of birth must match the
 * identity already confirmed from the BVN, then VFD's client/update.
 */
class KycNinTest extends TestCase
{
    use RefreshDatabase;

    private const NIN = '12345678901';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.kyc_url' => 'https://vfd-kyc.test',
            'vfd.access_token' => 'test-token',
            'kyc.nin_attempts_per_hour' => 5,
        ]);

        Cache::flush();

        // App-origin, screening and rate limits are tested elsewhere.
        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    private function tier1Customer(): User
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
            'tier' => 1,
            'date_of_birth' => '1990-05-14',
            'bvn_verified_at' => now(),
            'vfd_account_number' => '100' . random_int(1000000, 9999999),
            'vfd_account_name' => 'Ada Okafor',
        ])->save();

        return $user->fresh();
    }

    private function ninRecord(array $overrides = []): array
    {
        return [
            'status' => '00',
            'message' => 'Successful',
            'data' => array_merge([
                'valid' => true,
                'firstName' => 'ADA',
                'middleName' => 'CHIOMA',
                'lastName' => 'OKAFOR',
                'dateOfBirth' => '1990-05-14',
                'gender' => 'Female',
            ], $overrides),
        ];
    }

    private function fakeVfd(array $ninResponse, array $updateResponse = ['status' => '00', 'message' => 'Client updated']): void
    {
        Http::fake([
            'vfd-kyc.test/verify/nin' => Http::response($ninResponse),
            'vfd.test/wallet/client/update' => Http::response($updateResponse),
        ]);
    }

    private function ninLookups(): int
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/verify/nin'))->count();
    }

    private function upgrades(): int
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/client/update'))->count();
    }

    public function test_matching_nin_upgrades_the_customer_to_tier_2(): void
    {
        $user = $this->tier1Customer();
        $this->fakeVfd($this->ninRecord());
        Sanctum::actingAs($user);

        $this->postJson('/api/kyc/verify-nin', ['nin' => '123 4567 8901'])
            ->assertOk()
            ->assertJson(['tier' => 2, 'next_step' => 'address', 'daily_limit' => 200000]);

        $user->refresh();
        $this->assertSame(2, (int) $user->tier);
        $this->assertNotNull($user->nin_verified_at);
        $this->assertSame(self::NIN, $user->nin);
        $this->assertNotNull($user->nin_hash);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/client/update')
            && $r['accountNo'] === $user->vfd_account_number
            && $r['nin'] === self::NIN);

        $this->assertTrue(KycVerification::where('user_id', $user->id)->where('step', 'nin_lookup')->where('outcome', 'passed')->exists());
        $this->assertTrue(KycVerification::where('user_id', $user->id)->where('step', 'account_upgrade')->where('outcome', 'passed')->exists());

        $this->getJson('/api/kyc/status')->assertOk()->assertJson(['tier' => 2, 'next_step' => 'address', 'nin_verified' => true]);
    }

    public function test_a_different_name_is_refused(): void
    {
        $user = $this->tier1Customer();
        $this->fakeVfd($this->ninRecord(['firstName' => 'JOHN', 'middleName' => null, 'lastName' => 'BELLO']));
        Sanctum::actingAs($user);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])
            ->assertStatus(422)
            ->assertJsonValidationErrors('nin');

        $this->assertSame(1, (int) $user->fresh()->tier);
        $this->assertNull($user->fresh()->nin_verified_at);
        $this->assertSame(0, $this->upgrades());
        $this->assertTrue(KycVerification::where('user_id', $user->id)->where('step', 'nin_lookup')->where('outcome', 'failed')->exists());
    }

    public function test_a_different_date_of_birth_is_refused(): void
    {
        $user = $this->tier1Customer();
        $this->fakeVfd($this->ninRecord(['dateOfBirth' => '1988-01-02']));
        Sanctum::actingAs($user);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])->assertStatus(422)->assertJsonValidationErrors('nin');

        $this->assertSame(1, (int) $user->fresh()->tier);
        $this->assertSame(0, $this->upgrades());
    }

    public function test_a_nin_not_found_is_refused(): void
    {
        $user = $this->tier1Customer();
        $this->fakeVfd(['status' => '00', 'message' => 'Successful', 'data' => ['valid' => false]]);
        Sanctum::actingAs($user);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])->assertStatus(422)->assertJsonValidationErrors('nin');

        $this->assertSame(1, (int) $user->fresh()->tier);
    }

    public function test_a_nin_already_used_by_another_customer_is_refused_without_calling_vfd(): void
    {
        $other = $this->tier1Customer();
        $other->forceFill(['nin' => self::NIN, 'nin_hash' => \App\Support\IdentityMatch::hash(self::NIN), 'nin_verified_at' => now(), 'tier' => 2])->save();

        $user = $this->tier1Customer();
        $this->fakeVfd($this->ninRecord());
        Sanctum::actingAs($user);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])->assertStatus(422)->assertJsonValidationErrors('nin');

        $this->assertSame(0, $this->ninLookups());
        $this->assertSame(1, (int) $user->fresh()->tier);
    }

    public function test_a_failed_vfd_upgrade_keeps_tier_1_and_the_retry_does_not_repeat_the_lookup(): void
    {
        $user = $this->tier1Customer();
        Sanctum::actingAs($user);

        Http::fake([
            'vfd-kyc.test/verify/nin' => Http::response($this->ninRecord()),
            'vfd.test/wallet/client/update' => Http::sequence()
                ->push(['status' => '99', 'message' => 'Upgrade failed'])
                ->push(['status' => '00', 'message' => 'Client updated']),
        ]);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])
            ->assertStatus(502)
            ->assertJson(['retry' => true]);

        $this->assertSame(1, (int) $user->fresh()->tier);
        $this->assertNull($user->fresh()->nin_verified_at);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])->assertOk()->assertJson(['tier' => 2]);

        $this->assertSame(1, $this->ninLookups());
        $this->assertSame(2, $this->upgrades());
        $this->assertSame(2, (int) $user->fresh()->tier);
    }

    public function test_bvn_must_be_verified_first(): void
    {
        $user = $this->tier1Customer();
        $user->forceFill(['bvn_verified_at' => null, 'tier' => 0])->save();
        $this->fakeVfd($this->ninRecord());
        Sanctum::actingAs($user->fresh());

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])->assertStatus(422)->assertJsonValidationErrors('nin');

        $this->assertSame(0, $this->ninLookups());
    }

    public function test_the_nin_must_be_11_digits(): void
    {
        Sanctum::actingAs($this->tier1Customer());
        $this->fakeVfd($this->ninRecord());

        $this->postJson('/api/kyc/verify-nin', ['nin' => '12345'])->assertStatus(422)->assertJsonValidationErrors('nin');
    }

    public function test_vfd_unreachable_returns_503(): void
    {
        $user = $this->tier1Customer();
        Sanctum::actingAs($user);

        Http::fake([
            'vfd-kyc.test/verify/nin' => fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'),
        ]);

        $this->postJson('/api/kyc/verify-nin', ['nin' => self::NIN])->assertStatus(503);

        $this->assertSame(1, (int) $user->fresh()->tier);
    }
}
