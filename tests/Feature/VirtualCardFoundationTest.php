<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\User;
use App\Models\VirtualCard;
use App\Services\Cards\CardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VirtualCardFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cards.enabled' => true, 'cards.kyc_disk' => 'card-kyc-test']);
        config(['filesystems.disks.card-kyc-test' => ['driver' => 'local', 'root' => storage_path('framework/testing/card-kyc')]]);
        Storage::fake('card-kyc-test');
        Storage::disk('card-kyc-test')->buildTemporaryUrlsUsing(fn ($path) => "https://files.test/{$path}?signed=1");

        // App-origin, screening and rate limits are tested elsewhere. Route model
        // binding must stay on, so only these are switched off.
        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    private function customer(array $attrs = []): User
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

        $user->forceFill($attrs + [
            'status' => 'active',
            'tier' => 1,
            'bvn_verified_at' => now(),
            'date_of_birth' => '1994-05-10',
            'gender' => 'female',
            'pin' => '1234',
        ])->save();

        return $user->fresh();
    }

    /** A real 1x1 JPEG, so the tests don't need PHP's GD extension. */
    private function jpeg(string $name): UploadedFile
    {
        $bytes = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function card(User $user): VirtualCard
    {
        return VirtualCard::create([
            'user_id' => $user->id,
            'card_id' => 'card-' . Str::random(8),
            'card_type' => 'VISA',
            'masked_pan' => '411111******1111',
            'expiry' => '12/28',
            'status' => VirtualCard::ACTIVE,
        ]);
    }

    private function fakeSwychr(float $balance): void
    {
        Http::fake([
            '*/admin/login' => Http::response(['token' => 'test-token']),
            '*/get_virtual_card_details*' => Http::response(['card_list' => [
                'card_id' => 'x', 'balance' => $balance, 'status' => 'Active', 'expiry' => '12/28',
                'masked_pan' => '411111******1111', 'encrypted_cardnumber' => '4111111111111111', 'encrypted_cvv' => '123',
            ]]),
            '*/block_card' => Http::response(['message' => 'Card terminated successfully']),
            '*/create_full_user' => Http::response(['data' => ['user_id' => 'holder-123']]),
        ]);
    }

    public function test_profile_documents_are_saved_privately(): void
    {
        $user = $this->customer();
        Sanctum::actingAs($user);

        $this->getJson('/api/cards')->assertOk()->assertJsonPath('profile_status', 'documents_required');

        $this->post('/api/cards/profile', [
            'id_type' => 'NIN',
            'id_number' => '12345678901',
            'id_image' => $this->jpeg('nin.jpg'),
            'selfie' => $this->jpeg('selfie.jpg'),
            'address' => '12 Oba Adesida Road',
            'city' => 'Akure',
            'state' => 'Ondo',
            'postal_code' => '340001',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('profile_status', 'ready');

        $user->refresh();
        Storage::disk('card-kyc-test')->assertExists($user->card_id_image_path);
        Storage::disk('card-kyc-test')->assertExists($user->card_selfie_path);

        // Never sent back to the app.
        $this->assertArrayNotHasKey('card_id_number', $user->toArray());
        $this->assertArrayNotHasKey('card_id_image_path', $user->toArray());
    }

    public function test_a_passport_needs_an_expiry_date(): void
    {
        Sanctum::actingAs($this->customer());

        $this->post('/api/cards/profile', [
            'id_type' => 'PASSPORT',
            'id_number' => 'A12345678',
            'id_image' => $this->jpeg('passport.jpg'),
            'selfie' => $this->jpeg('selfie.jpg'),
            'address' => '12 Oba Adesida Road',
            'city' => 'Akure',
            'state' => 'Ondo',
            'postal_code' => '340001',
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('id_expiry');
    }

    public function test_the_cardholder_profile_uses_real_details_and_document_links(): void
    {
        $this->fakeSwychr(0);
        $user = $this->customer([
            'card_id_type' => 'NIN',
            'card_id_number' => '12345678901',
            'card_id_image_path' => 'card-kyc/1/id.jpg',
            'card_selfie_path' => 'card-kyc/1/selfie.jpg',
            'card_billing_address' => ['address' => '12 Oba Adesida Road', 'city' => 'Akure', 'state' => 'Ondo', 'postal_code' => '340001'],
            'card_kyc_uploaded_at' => now(),
        ]);

        $holder = app(CardService::class)->ensureCardholder($user);

        $this->assertSame('holder-123', $holder);

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'create_full_user')) {
                return false;
            }

            $body = $request->data();

            return $body['dob'] === '1994-05-10'
                && $body['id_proof_no'] === '12345678901'
                && $body['postal_code'] === '340001'
                && $body['livelyness_img'] === 'https://files.test/card-kyc/1/selfie.jpg?signed=1'
                && !str_contains(json_encode($body), 'placeholder');
        });
    }

    public function test_a_card_with_money_on_it_cannot_be_closed(): void
    {
        $this->fakeSwychr(5.25);
        $user = $this->customer();
        $card = $this->card($user);
        Sanctum::actingAs($user);

        $this->postJson("/api/cards/{$card->id}/terminate", ['pin' => '1234'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('card');

        $this->assertSame(VirtualCard::ACTIVE, $card->fresh()->status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'block_card'));
    }

    public function test_card_details_need_the_pin_and_are_not_cached(): void
    {
        $this->fakeSwychr(5);
        $user = $this->customer();
        $card = $this->card($user);
        Sanctum::actingAs($user);

        $this->postJson("/api/cards/{$card->id}/reveal", ['pin' => '9999'])->assertStatus(422);

        $this->postJson("/api/cards/{$card->id}/reveal", ['pin' => '1234'])
            ->assertOk()
            ->assertJsonPath('card.card_number', '4111111111111111')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_another_customers_card_is_not_found(): void
    {
        $owner = $this->customer();
        $card = $this->card($owner);
        Sanctum::actingAs($this->customer());

        $this->postJson("/api/cards/{$card->id}/freeze")->assertStatus(404);
    }
}
