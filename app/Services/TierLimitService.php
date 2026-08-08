<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;

class TierLimitService
{
    /**
     * Daily transaction limits and max balance per tier, in NGN.
     * Adjust these to match your actual CBN-compliant thresholds —
     * these are reasonable placeholders based on typical Nigerian
     * tiered-KYC structures, not officially confirmed figures for
     * your specific BaaS partner.
     */
    private const LIMITS = [
        0 => ['daily' => 0, 'max_balance' => 0],
        1 => ['daily' => 50_000, 'max_balance' => 300_000],
        2 => ['daily' => 200_000, 'max_balance' => 500_000],
        3 => ['daily' => 1_000_000, 'max_balance' => null], // null = no cap
    ];

    public function dailyLimitFor(User $user): float
    {
        return self::LIMITS[$user->tier]['daily'] ?? 0;
    }

    public function maxBalanceFor(User $user): ?float
    {
        return self::LIMITS[$user->tier]['max_balance'] ?? 0;
    }

    /**
     * Sum of all successful debit transactions today, across every type
     * (transfers, bills, etc.) — not just bank transfers, since the CBN
     * daily cap applies to total outflow, not one transaction category.
     */
    public function amountSpentToday(User $user): float
    {
        return (float) Transaction::where('user_id', $user->id)
            ->where('type', 'debit')
            ->where('status', 'successful')
            ->whereDate('created_at', Carbon::today())
            ->sum('amount');
    }

    public function remainingDailyLimit(User $user): float
    {
        return max(0, $this->dailyLimitFor($user) - $this->amountSpentToday($user));
    }

    /**
     * Throws a friendly error if this amount would exceed the user's
     * remaining daily limit for their tier.
     */
    public function assertWithinLimit(User $user, float $amount): void
    {
        $remaining = $this->remainingDailyLimit($user);

        if ($amount > $remaining) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'amount' => ["This exceeds your daily transaction limit. You have ₦" . number_format($remaining, 2) . " remaining today. Verify your identity further to increase your limit."],
            ]);
        }
    }

}