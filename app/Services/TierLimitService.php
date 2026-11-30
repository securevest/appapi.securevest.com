<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\CardOperation;
use App\Models\CurrencyConversion;
use App\Models\SavingsMovement;
use App\Models\Transaction;
use App\Models\TransferOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Daily limits and maximum balances by KYC tier, in NGN.
 *
 * Daily limits come from config/kyc.php (the one source):
 *   Tier 1 ₦50,000 | Tier 2 ₦200,000 | Tier 3 ₦1,000,000
 * Maximum balances follow CBN's tiers:
 *   Tier 1 ₦300,000 | Tier 2 ₦500,000 | Tier 3 no cap
 *
 * "Spent today" is every NAIRA debit today INCLUDING fees (total_amount),
 * less anything returned today: failed transfers, savings deposits the bank
 * reversed, Naira-to-dollar conversions that were reversed, card payments
 * made in Naira that were refunded, and bills that were refunded. Dollar debits are not Naira and never
 * count. Reserved items count straight away, so several started at once
 * can't add up to more than the limit.
 */
class TierLimitService
{
    private const MAX_BALANCE = [
        0 => 0,
        1 => 300_000,
        2 => 500_000,
        3 => null, // no cap
    ];

    public function dailyLimitFor(User $user): float
    {
        return (float) (config('kyc.daily_limits')[(int) $user->tier] ?? 0);
    }

    /** null = no cap. An unknown tier gets a cap of 0. */
    public function maxBalanceFor(User $user): ?float
    {
        $tier = (int) $user->tier;

        // array_key_exists, not ??: a null value here means "no cap", and ??
        // would treat it as missing and turn it into 0.
        if (!array_key_exists($tier, self::MAX_BALANCE)) {
            return 0.0;
        }

        $max = self::MAX_BALANCE[$tier];

        return $max === null ? null : (float) $max;
    }

    public function amountSpentToday(User $user): float
    {
        $today = Carbon::today();

        $debits = (float) Transaction::where('user_id', $user->id)
            ->where('type', 'debit')
            ->where('currency', 'NGN')
            ->where('status', 'successful')
            ->whereDate('created_at', $today)
            ->sum('total_amount');

        $failedTransfers = (float) TransferOrder::where('user_id', $user->id)
            ->where('status', TransferOrder::FAILED)
            ->whereDate('created_at', $today)
            ->sum('total');

        $reversedSavings = (float) SavingsMovement::where('user_id', $user->id)
            ->where('direction', 'in')
            ->where('status', SavingsMovement::REVERSED)
            ->whereDate('created_at', $today)
            ->sum('amount');

        $reversedConversions = (float) CurrencyConversion::where('user_id', $user->id)
            ->where('direction', CurrencyConversion::NGN_TO_USD)
            ->where('status', CurrencyConversion::REVERSED)
            ->whereDate('created_at', $today)
            ->sum('ngn_amount');

        $refundedCardPayments = (float) CardOperation::where('user_id', $user->id)
            ->where('paid_in', 'NGN')
            ->where('status', CardOperation::REVERSED)
            ->whereDate('created_at', $today)
            ->sum('ngn_amount');

        $refundedBills = (float) BillPayment::where('user_id', $user->id)
            ->where('status', BillPayment::REVERSED)
            ->whereNotNull('reversal_transaction_id')
            ->whereDate('created_at', $today)
            ->sum('amount');

        return max(0, round($debits - $failedTransfers - $reversedSavings - $reversedConversions - $refundedCardPayments - $refundedBills, 2));
    }

    public function remainingDailyLimit(User $user): float
    {
        return max(0, round($this->dailyLimitFor($user) - $this->amountSpentToday($user), 2));
    }

    /** $amount is in Naira and includes any fees. */
    public function assertWithinLimit(User $user, float $amount): void
    {
        $remaining = $this->remainingDailyLimit($user);

        if ($amount > $remaining + 0.005) {
            throw ValidationException::withMessages([
                'amount' => ['This exceeds your daily transaction limit (including charges). You have ₦' . number_format($remaining, 2) . ' remaining today. Verify your identity further to increase your limit.'],
            ]);
        }
    }
}
