<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\TesterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TesterKycTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['vfd.enabled' => false, 'app.mobile_app_secret' => 'test-secret']);
        Http::fake();
    }

    private function user(string $email, string $username, bool $tester): User
    {
        if ($tester) {
            app(TesterService::class)->add($email);
        }

        return User::create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => $username,
            'email' => $email,
            'password' => 'Password123!',
        ])->fresh();
    }

    private function asApp(User $user, string $method, string $uri, array $data = [])
    {
        Sanctum::actingAs($user);

        return $this->withHeaders(['X-Client-Platform' => 'android', 'X-App-Secret' => 'test-secret'])
            ->json($method, "/api/{$uri}", $data);
    }

    private function selfie(): string
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not installed.');
        }

        $img = imagecreatetruecolor(800, 800);
        ob_start();
        imagejpeg($img);

        return base64_encode((string) ob_get_clean());
    }

    public function test_a_tester_goes_through_every_tier_with_any_details(): void
    {
        $user = $this->user('boss@example.com', 'boss1', true);

        $this->asApp($user, 'POST', 'kyc/verify-bvn', [
            'bvn' => '22222222222', 'date_of_birth' => '1990-01-01', 'first_name' => 'Ada', 'last_name' => 'Obi',
        ])->assertOk()->assertJson(['next_step' => 'selfie']);

        $this->asApp($user, 'POST', 'kyc/verify-selfie', ['selfie' => $this->selfie()])
            ->assertOk()->assertJson(['tier' => 1]);

        $user->refresh();
        $this->assertSame(10, strlen($user->vfd_account_number));
        $this->assertStringStartsWith('99', $user->vfd_account_number);

        $this->asApp($user, 'POST', 'kyc/verify-nin', ['nin' => '33333333333'])
            ->assertOk()->assertJson(['tier' => 2]);

        $this->assertSame(2, (int) $user->fresh()->tier);

        // Nothing went to VFD.
        Http::assertNothingSent();
    }

    public function test_a_regular_customer_still_needs_vfd(): void
    {
        $user = $this->user('real@example.com', 'real1', false);

        $this->asApp($user, 'POST', 'kyc/verify-bvn', [
            'bvn' => '22222222222', 'date_of_birth' => '1990-01-01', 'first_name' => 'Ada', 'last_name' => 'Obi',
        ])->assertStatus(503);
    }

    public function test_a_tester_is_not_in_test_mode_once_vfd_is_on(): void
    {
        $user = $this->user('boss@example.com', 'boss1', true);
        config(['vfd.enabled' => true]);

        $this->asApp($user, 'POST', 'kyc/verify-bvn', [
            'bvn' => '22222222222', 'date_of_birth' => '1990-01-01', 'first_name' => 'Ada', 'last_name' => 'Obi',
        ])->assertStatus(503); // VFD keys are not set in tests, so the real check is unavailable
    }

    public function test_me_says_whether_test_mode_is_on(): void
    {
        $tester = $this->user('boss@example.com', 'boss1', true);
        $real = $this->user('real@example.com', 'real1', false);

        $this->asApp($tester, 'GET', 'me')->assertOk()->assertJson(['test_mode' => true]);
        $this->asApp($real, 'GET', 'me')->assertOk()->assertJson(['test_mode' => false]);
    }
}
