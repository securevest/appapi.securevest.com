<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\Admin;
use App\Models\PromoBanner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PromoBannersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $aliases = app('router')->getMiddleware();
        $this->withoutMiddleware(array_filter([
            $aliases['app.origin'] ?? null,
            $aliases['balance.integrity'] ?? null,
            EnsureScreeningCleared::class,
            ThrottleRequests::class,
        ]));
    }

    private function customer(): User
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
        $user->forceFill(['status' => 'active'])->save();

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

    public function test_app_gets_live_banners_in_order(): void
    {
        PromoBanner::create(['title' => 'Hidden', 'body' => 'Off', 'icon' => 'star', 'tint' => 'gold', 'action' => 'savings', 'is_active' => false, 'sort_order' => 0]);
        PromoBanner::create(['title' => 'Later', 'body' => 'Not yet', 'icon' => 'star', 'tint' => 'gold', 'action' => 'savings', 'is_active' => true, 'starts_at' => now()->addDay()]);

        Sanctum::actingAs($this->customer());

        $res = $this->getJson('/api/promos')->assertOk();

        // Only the three starting banners, in order.
        $this->assertSame(['Savings Challenge 2026', 'Buy data instantly', 'Get your SecureVest card'], collect($res->json('promos'))->pluck('title')->all());
        $this->assertSame('data', $res->json('promos.1.action'));
    }

    public function test_super_admin_manages_banners(): void
    {
        Sanctum::actingAs($this->admin('super_admin'));

        $id = $this->postJson('/api/admin/promo-banners', [
            'title' => 'Refer a friend',
            'body' => 'Earn when they verify.',
            'icon' => 'gift',
            'tint' => 'green',
            'action' => 'refer',
            'is_active' => true,
            'sort_order' => 0,
        ])->assertCreated()->json('banner.id');

        $this->putJson("/api/admin/promo-banners/{$id}", [
            'title' => 'Read our blog',
            'body' => 'Tips on saving.',
            'icon' => 'info',
            'tint' => 'gold',
            'action' => 'link',
            'url' => 'http://example.com',
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('url');

        $this->putJson("/api/admin/promo-banners/{$id}", [
            'title' => 'Read our blog',
            'body' => 'Tips on saving.',
            'icon' => 'info',
            'tint' => 'gold',
            'action' => 'link',
            'url' => 'https://securevests.com/blog',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('banner.button_label', 'Go');

        $this->deleteJson("/api/admin/promo-banners/{$id}")->assertOk();
        $this->assertNull(PromoBanner::find($id));
    }

    public function test_other_roles_cannot_manage_banners(): void
    {
        Sanctum::actingAs($this->admin('support'));
        $this->getJson('/api/admin/promo-banners')->assertForbidden();
    }
}
