<?php

namespace Tests\Feature;

use App\Models\KycVerification;
use App\Models\User;
use App\Support\IdentityMatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KycTier1Test extends TestCase
{
    use RefreshDatabase;

    private array $headers = ['X-Client-Platform' => 'android', 'X-App-Secret' => 'test-secret', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.mobile_app_secret' => 'test-secret',
            'vfd.enabled' => true,
            'vfd.base_url' => 'https://vfd.test/wallet',
            'vfd.kyc_url' => 'https://vfd.test/kyc',
            'vfd.access_token' => 'test-token',
        ]);
    }

    private function user(): User
    {
        $user = User::forceCreate([
            'username' => 'kyctest' . random_int(1000, 9999),
            'email' => 'kyc' . random_int(1000, 9999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 0,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * A valid 600x800 PNG built in plain PHP (no GD needed), so the selfie
     * passes the request's format and size checks. VFD's replies are faked.
     */
    private function selfie(int $width = 600, int $height = 800): string
    {
        $chunk = function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };

        $row = "\x00" . str_repeat("\x80", $width);        // filter byte + one grey pixel per column
        $pixels = gzcompress(str_repeat($row, $height));

        $png = "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0)) // 8-bit greyscale
            . $chunk('IDAT', $pixels)
            . $chunk('IEND', '');

        return base64_encode($png);
    }

    private function fakeVfd(float $liveness = 0.93, bool $match = true): void
    {
        Http::fake([
            'https://vfd.test/wallet/client?*' => Http::response(['status' => '00', 'data' => [
                'firstName' => 'ADA', 'middleName' => 'GRACE', 'lastName' => 'OBI',
                'dateOfBirth' => '15-Feb-1994', 'gender' => 'Female', 'phoneNo' => '08000000000',
            ]]),
            'https://vfd.test/wallet/checkliveness' => Http::response(['status' => '00', 'data' => [
                'probability' => (string) $liveness, 'score' => '1.2', 'quality' => '0.8',
            ]]),
            'https://vfd.test/kyc/image/match' => Http::response(['status' => '00', 'data' => [
                'isMatch' => $match, 'similarityScore' => $match ? 88.5 : 20.1,
            ]]),
            'https://vfd.test/wallet/client/tiers/individual*' => Http::response(['status' => '00', 'data' => [
                'accountNo' => '1001234567', 'firstname' => 'ADA', 'lastname' => 'OBI',
            ]]),
        ]);
    }

    private function bvn(array $overrides = [])
    {
        return $this->withHeaders($this->headers)->postJson('/api/kyc/verify-bvn', $overrides + [
            'bvn' => '22212345678',
            'date_of_birth' => '1994-02-15',
            'first_name' => 'Ada',
            'last_name' => 'Obi',
        ]);
    }

    public function test_bvn_then_selfie_opens_a_vfd_account(): void
    {
        $user = $this->user();
        $this->fakeVfd();

        $this->bvn()->assertOk()->assertJsonPath('next_step', 'selfie');

        $this->withHeaders($this->headers)
            ->postJson('/api/kyc/verify-selfie', ['selfie' => $this->selfie()])
            ->assertOk()
            ->assertJsonPath('account.account_number', '1001234567');

        $user->refresh();
        $this->assertSame(1, (int) $user->tier);
        $this->assertNotNull($user->bvn_verified_at);
        $this->assertSame('1001234567', $user->vfd_account_number);
        $this->assertSame(IdentityMatch::hash('22212345678'), $user->bvn_hash);
        $this->assertDatabaseHas('virtual_accounts', ['user_id' => $user->id, 'provider' => 'vfd', 'account_number' => '1001234567']);
        $this->assertSame(4, KycVerification::where('user_id', $user->id)->where('outcome', 'passed')->count());
    }

    public function test_failed_liveness_stops_before_face_match_and_account_creation(): void
    {
        $user = $this->user();
        $this->fakeVfd(liveness: 0.2);

        $this->bvn()->assertOk();

        $this->withHeaders($this->headers)
            ->postJson('/api/kyc/verify-selfie', ['selfie' => $this->selfie()])
            ->assertStatus(422);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/image/match'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/client/tiers/individual'));
        $this->assertSame(0, (int) $user->fresh()->tier);
    }

    public function test_date_of_birth_mismatch_is_refused(): void
    {
        $this->user();
        $this->fakeVfd();

        $this->bvn(['date_of_birth' => '1990-01-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_of_birth');
    }

    public function test_a_bvn_already_used_by_another_customer_is_refused(): void
    {
        User::forceCreate([
            'username' => 'other' . random_int(1000, 9999),
            'email' => 'other' . random_int(1000, 9999) . '@example.com',
            'password' => 'Password123!',
            'status' => 'active',
            'tier' => 1,
            'bvn_hash' => IdentityMatch::hash('22212345678'),
        ]);

        $this->user();
        $this->fakeVfd();

        $this->bvn()->assertStatus(422)->assertJsonValidationErrors('bvn');
        Http::assertNothingSent();
    }
}