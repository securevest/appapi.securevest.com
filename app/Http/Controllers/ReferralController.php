<?php

namespace App\Http\Controllers;

use App\Models\ReferralReward;
use App\Models\User;
use App\Services\ReferralSettingsService;
use Illuminate\Http\Request;

class ReferralController extends Controller
{
    public function __construct(private ReferralSettingsService $settings) {}

    public function show(Request $request)
    {
        $user = $request->user();

        if (!$user->referral_code) {
            $user->forceFill(['referral_code' => User::generateReferralCode($user->username)])->save();
        }

        $rewards = ReferralReward::where('referrer_id', $user->id)
            ->with('referredUser:id,username,first_name,last_name')
            ->orderByDesc('created_at')
            ->get();

        $totalPaid = $rewards->where('status', 'paid')->sum('amount');
        $totalPending = $rewards->where('status', 'pending')->sum('amount');
        $referredCount = User::where('referred_by', $user->id)->count();

        return response()->json([
            'referral_code' => $user->referral_code,
            'reward_amount' => $this->settings->get('referral_reward_amount', 500.0),
            'total_paid' => (float) $totalPaid,
            'total_pending' => (float) $totalPending,
            'referred_count' => $referredCount,
            'rewards' => $rewards,
        ]);
    }
}