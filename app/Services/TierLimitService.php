<?php

namespace App\Services;

use App\Models\AmlAlert;
use App\Models\BillPayment;
use App\Models\CardOperation;
use App\Models\CurrencyConversion;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\TransferOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Daily limits and maximum balances by KYC tier, in NGN.
 *
 * Daily limits and maximum balances come from TierLimits, which admins
 * change in Settings. Starting values (as agreed with VFD):
 *   Daily   Tier 1 ₦50,000  | Tier 2 ₦200,000 | Tier 3 ₦1,000,000
 *   Balance Tier 1 ₦300,000 | Tier 2 ₦500,000 | Tier 3 no cap
 *
 * "Spent today" is every NAIRA debit today INCLUDING fees (total_amount),
 * less anything returned today: failed transfers, savings deposits the bank
 * reversed, Naira-to-dollar conversions that were reversed, card payments
 * made in Naira that were refunded, and bills that were refunded. Dollar debits are not Naira and never
 * count. Reserved items count straight away, so several started at once
 * can't add up to more than the limit. Money put into savings counts too.
 *
 * The maximum balance is for everything a customer holds in Naira with
 * SecureVest: the wallet PLUS savings (CBN tiered KYC: the cumulative balance
 * at any time). Dollars have their own cap. Tier 0 can't move money at all.
 */
class TierLimitService
{
    public function __construct(private TierLimits $limits) {}

    public function dailyLimitFor(User $user): float
    {
        return $this->limits->dailyLimit((int) $user->tier);
    }

    /** null = no cap. Tier 0 or an unknown tier gets a cap of 0. */
    public function maxBalanceFor(User $user): ?float
    {
        return $this->limits->maxBalance((int) $user->tier);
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
    public function assertWithinLimit(User $user, float $amount, string $field = 'amount'): void
    {
        if ((int) $user->tier < 1) {
            throw ValidationException::withMessages([
                $field => ['Please verify your identity to send, save and pay. It only takes your BVN and a selfie.'],
            ]);
        }

        $remaining = $this->remainingDailyLimit($user);

        if ($amount > $remaining + 0.005) {
            $left = $remaining > 0
                ? 'You have ₦' . $this->naira($remaining) . ' left today.'
                : "You've used today's limit of ₦" . $this->naira($this->dailyLimitFor($user)) . '.';

            throw ValidationException::withMessages([
                $field => ['This exceeds your daily transaction limit (including charges). ' . $left . ' ' . $this->dailyUpgradeHint((int) $user->tier)],
            ]);
        }
    }

    /** What the customer can do about the daily limit at their tier. */
    public function dailyUpgradeHint(int $tier): string
    {
        return match ($tier) {
            1 => 'Upgrade to Tier 2 by adding your NIN, and send up to ₦' . $this->naira($this->limits->dailyLimit(2)) . ' a day.',
            2 => 'Upgrade to Tier 3 by verifying your address, and send up to ₦' . $this->naira($this->limits->dailyLimit(3)) . ' a day.',
            default => 'Need a higher limit? Contact our support team and we will review it for you.',
        };
    }

    /** Explains the customer's own maximum balance and how to raise it. */
    public function holdLimitMessage(User $user): string
    {
        $tier = (int) $user->tier;
        $max = $this->maxBalanceFor($user);
        $intro = "Tier {$tier} accounts can hold up to ₦" . $this->naira((float) $max) . ' across your wallet and savings.';

        $next = $tier < 3 ? $this->limits->maxBalance($tier + 1) : null;
        $upgrade = $next === null ? 'remove the limit' : 'hold up to ₦' . $this->naira($next);

        return $intro . ' ' . match ($tier) {
            1 => "Upgrade to Tier 2 by adding your NIN to {$upgrade}.",
            2 => "Upgrade to Tier 3 by verifying your address to {$upgrade}.",
            default => 'Need a higher limit? Contact our support team and we will review it for you.',
        };
    }

    private function naira(float $amount): string
    {
        return number_format($amount, fmod($amount, 1.0) == 0.0 ? 0 : 2);
    }

    /**
     * Naira held in savings: every active or completed plan, plus money on its
     * way in or out of savings (reserved), so nothing is missed mid-move.
     */
    public function savingsHeld(User $user): float
    {
        $plans = (float) SavingsPlan::where('user_id', $user->id)
            ->whereIn('status', ['active', 'completed'])
            ->sum('saved_amount');

        $moving = (float) SavingsMovement::where('user_id', $user->id)
            ->where('status', SavingsMovement::RESERVED)
            ->sum('amount');

        return round($plans + $moving, 2);
    }

    /** Wallet + savings, in Naira. */
    public function nairaHeld(User $user): float
    {
        return round((float) $user->ngn_balance + $this->savingsHeld($user), 2);
    }

    /**
     * Refuses $incoming Naira if the customer would then hold more than their
     * tier allows (wallet + savings). Pass the locked user row.
     */
    public function assertCanHold(User $user, float $incoming, string $message, string $field = 'amount'): void
    {
        $max = $this->maxBalanceFor($user);

        if ($max !== null && round($this->nairaHeld($user) + $incoming, 2) > $max + 0.005) {
            throw ValidationException::withMessages([$field => [$message]]);
        }
    }

    /**
     * Money we can't refuse (a bank transfer that has already arrived at VFD)
     * took the customer over their tier's maximum: raise one AML alert a day
     * for compliance to review. Never throws.
     */
    public function flagIfOverMaxBalance(User $user, string $source, array $context = []): ?AmlAlert
    {
        try {
            $max = $this->maxBalanceFor($user);
            $wallet = round((float) $user->ngn_balance, 2);
            $savings = $this->savingsHeld($user);
            $total = round($wallet + $savings, 2);

            if ($max === null || $total <= $max + 0.005) {
                return null;
            }

            $windowKey = 'tier_balance:' . now()->toDateString();

            $existing = AmlAlert::where('user_id', $user->id)
                ->where('rule', 'tier_balance_exceeded')
                ->where('window_key', $windowKey)
                ->first();

            if ($existing) {
                return $existing;
            }

            return AmlAlert::create([
                'user_id' => $user->id,
                'rule' => 'tier_balance_exceeded',
                'severity' => 'medium',
                'window_key' => $windowKey,
                'summary' => 'Holds ₦' . number_format($total, 2) . ' (wallet + savings), above the Tier ' . (int) $user->tier
                    . ' maximum of ₦' . number_format($max, 2) . ', after ' . $source . '.',
                'details' => $context + [
                    'tier' => (int) $user->tier,
                    'max_balance' => $max,
                    'wallet' => $wallet,
                    'savings' => $savings,
                    'total' => $total,
                    'over_by' => round($total - $max, 2),
                    'source' => $source,
                ],
                'status' => 'open',
            ]);
        } catch (\Throwable $e) {
            Log::critical('Could not raise the tier balance alert', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
