<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureScreeningCleared;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ScreeningTierTest extends TestCase
{
    private function screeningResultCode(int $tier, string $status, bool $bvn = true): int
    {
        config(['screening.enforce' => true]);

        $user = new User();
        $user->forceFill([
            'tier' => $tier,
            'screening_status' => $status,
            'bvn_verified_at' => $bvn ? now() : null,
            'is_tester' => false,
        ]);

        $request = Request::create('/x', 'POST');
        $request->setUserResolver(fn () => $user);

        $response = (new EnsureScreeningCleared())->handle(
            $request,
            fn () => new Response('ok', 200)
        );

        return $response->getStatusCode();
    }

    public function test_tier_1_and_2_can_move_money_without_screening(): void
    {
        $this->assertSame(200, $this->screeningResultCode(1, 'pending'));
        $this->assertSame(200, $this->screeningResultCode(2, 'pending'));
    }

    public function test_tier_3_is_blocked_until_cleared(): void
    {
        $this->assertSame(403, $this->screeningResultCode(3, 'pending'));
        $this->assertSame(200, $this->screeningResultCode(3, 'cleared'));
    }

    public function test_rejected_is_blocked_at_every_tier(): void
    {
        $this->assertSame(403, $this->screeningResultCode(1, 'rejected'));
        $this->assertSame(403, $this->screeningResultCode(3, 'rejected'));
    }

    public function test_identity_check_still_required(): void
    {
        $this->assertSame(403, $this->screeningResultCode(1, 'pending', false));
    }
}
