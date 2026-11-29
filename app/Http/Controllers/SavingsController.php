<?php

namespace App\Http\Controllers;

use App\Http\Requests\Savings\CreateSavingsPlanRequest;
use App\Http\Requests\Savings\TopUpSavingsRequest;
use App\Http\Requests\Savings\WithdrawSavingsRequest;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SavingsLedger;
use App\Services\SavingsSettingsService;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Locking rule for every money movement:
 *   1. lock the user's row, 2. lock the plan's row (if any),
 *   3. re-read balance and status, 4. change, 5. record the ledger entry,
 * all inside one DB transaction. The scheduled savings commands lock in the
 * same order, so two operations can never interleave on one wallet or plan.
 */
class SavingsController extends Controller
{
    use VerifiesPin;

    public function __construct(
        private SavingsSettingsService $settings,
        private SavingsLedger $ledger,
    ) {}

    public function index(Request $request)
    {
        $plans = $request->user()->savingsPlans()
            ->whereIn('status', ['active', 'matured'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['plans' => $plans]);
    }

    public function store(CreateSavingsPlanRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        return match ($data['type']) {
            'fixed' => $this->createFixed($request, $user, $data),
            'target' => $this->createTarget($user, $data),
            'flexi' => $this->createFlexi($request, $user, $data),
        };
    }

    private function rateForTenure(int $days): float
    {
        if ($days >= 7 && $days <= 60) {
            return $this->settings->get('fixed_tier_1_rate', 15.0);
        }
        if ($days >= 61 && $days <= 180) {
            return $this->settings->get('fixed_tier_2_rate', 16.0);
        }
        if ($days >= 181 && $days <= 364) {
            return $this->settings->get('fixed_tier_3_rate', 17.0);
        }
        if ($days >= 365 && $days <= 1000) {
            return $this->settings->get('fixed_tier_4_rate', 18.0);
        }
        return $this->settings->get('fixed_tier_1_rate', 15.0);
    }

    private function createFixed(Request $request, User $user, array $data)
    {
        $principal = round((float) $data['principal_amount'], 2);
        $tenureDays = (int) $data['tenure_days'];
        $disableInterest = (bool) ($data['disable_interest'] ?? false);
        $rate = $disableInterest ? 0.0 : $this->rateForTenure($tenureDays);

        $plan = DB::transaction(function () use ($request, $user, $data, $principal, $tenureDays, $rate, $disableInterest) {
            $wallet = $this->lockUser($user);

            if ((float) $wallet->ngn_balance < $principal) {
                throw ValidationException::withMessages([
                    'principal_amount' => ['Insufficient wallet balance.'],
                ]);
            }

            $balanceBefore = (float) $wallet->ngn_balance;
            $balanceAfter = round($balanceBefore - $principal, 2);
            $wallet->forceFill(['ngn_balance' => $balanceAfter])->save();

            $plan = SavingsPlan::create([
                'user_id' => $wallet->id,
                'type' => 'fixed',
                'title' => $data['title'],
                'currency' => 'NGN',
                'saved_amount' => $principal,
                'principal_amount' => $principal,
                'interest_rate' => $rate,
                'interest_disabled' => $disableInterest,
                'tenure_days' => $tenureDays,
                'start_date' => now()->toDateString(),
                'maturity_date' => now()->addDays($tenureDays)->toDateString(),
                'auto_renew' => (bool) ($data['auto_renew'] ?? false),
                'is_locked' => true,
                'status' => 'active',
            ]);

            $this->ledger->record($wallet, 'debit', $principal, $balanceBefore, $balanceAfter, "Fixed savings: {$data['title']}", request: $request);

            return $plan;
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'savings_plan_created',
            description: "Fixed savings plan created: {$plan->title}",
            request: $request,
            metadata: ['plan_id' => $plan->id, 'type' => 'fixed'],
        );

        return response()->json(['message' => 'Fixed savings plan created.', 'plan' => $plan], 201);
    }

    private function createTarget(User $user, array $data)
    {
        // No money moves at creation; contributions are debited on schedule.
        $targetAmount = (float) $data['target_amount'];
        $startDate = \Carbon\Carbon::parse($data['start_date']);
        $targetDate = \Carbon\Carbon::parse($data['target_date']);
        $frequency = $data['frequency'];

        $periods = match ($frequency) {
            'daily' => max(1, $startDate->diffInDays($targetDate)),
            'weekly' => max(1, (int) ceil($startDate->diffInDays($targetDate) / 7)),
            'monthly' => max(1, $startDate->diffInMonths($targetDate)),
            default => 1,
        };

        $contributionAmount = round($targetAmount / $periods, 2);

        $plan = SavingsPlan::create([
            'user_id' => $user->id,
            'type' => 'target',
            'title' => $data['title'],
            'category' => $data['category'] ?? null,
            'currency' => 'NGN',
            'saved_amount' => 0,
            'target_amount' => $targetAmount,
            'target_date' => $data['target_date'],
            'frequency' => $frequency,
            'contribution_amount' => $contributionAmount,
            'next_contribution_date' => $data['start_date'],
            'auto_debit' => true,
            'custom_deduction_time' => (bool) ($data['custom_deduction_time'] ?? false),
            'deduction_time' => $data['deduction_time'] ?? null,
            'status' => 'active',
        ]);

        ActivityLogger::log(
            userId: $user->id,
            action: 'savings_plan_created',
            description: "Target savings plan created: {$plan->title}",
            metadata: ['plan_id' => $plan->id, 'type' => 'target', 'contribution_amount' => $contributionAmount],
        );

        return response()->json(['message' => 'Target savings plan created.', 'plan' => $plan], 201);
    }

    private function createFlexi(Request $request, User $user, array $data)
    {
        $startingAmount = round((float) $data['starting_amount'], 2);
        $halal = (bool) ($data['halal_option'] ?? false);
        $autoSaveEnabled = (bool) ($data['auto_save_enabled'] ?? false);

        $plan = DB::transaction(function () use ($request, $user, $data, $startingAmount, $halal, $autoSaveEnabled) {
            $wallet = $this->lockUser($user);

            if ((float) $wallet->ngn_balance < $startingAmount) {
                throw ValidationException::withMessages([
                    'starting_amount' => ['Insufficient wallet balance.'],
                ]);
            }

            $balanceBefore = (float) $wallet->ngn_balance;
            $balanceAfter = round($balanceBefore - $startingAmount, 2);
            $wallet->forceFill(['ngn_balance' => $balanceAfter])->save();

            $plan = SavingsPlan::create([
                'user_id' => $wallet->id,
                'type' => 'flexi',
                'title' => $data['title'],
                'currency' => 'NGN',
                'saved_amount' => $startingAmount,
                'interest_rate' => $this->settings->get('flexi_interest_rate', 15.0),
                'interest_disabled' => $halal,
                'frequency' => $autoSaveEnabled ? ($data['auto_save_frequency'] ?? null) : null,
                'contribution_amount' => $autoSaveEnabled ? ($data['auto_save_amount'] ?? null) : null,
                'next_contribution_date' => $autoSaveEnabled ? now()->addDay()->toDateString() : null,
                'auto_debit' => $autoSaveEnabled,
                'status' => 'active',
            ]);

            $this->ledger->record($wallet, 'debit', $startingAmount, $balanceBefore, $balanceAfter, "Flexi savings: {$data['title']}", request: $request);

            return $plan;
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'savings_plan_created',
            description: "Flexi savings plan created: {$plan->title}",
            request: $request,
            metadata: ['plan_id' => $plan->id, 'type' => 'flexi'],
        );

        return response()->json(['message' => 'Flexi savings plan created.', 'plan' => $plan], 201);
    }

    public function withdraw(WithdrawSavingsRequest $request, SavingsPlan $plan)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        if ((int) $plan->user_id !== (int) $user->id) {
            abort(403);
        }

        $requestedAmount = isset($data['amount']) ? round((float) $data['amount'], 2) : null;

        return DB::transaction(function () use ($request, $user, $plan, $requestedAmount) {
            $wallet = $this->lockUser($user);
            $locked = $this->lockPlan($plan);

            if (!in_array($locked->status, ['active', 'completed'], true)) {
                throw ValidationException::withMessages([
                    'plan' => ['This plan cannot be withdrawn from.'],
                ]);
            }

            if ($locked->type === 'fixed' && $locked->status === 'active') {
                return $this->withdrawFixedEarly($request, $wallet, $locked);
            }

            if ($locked->type === 'flexi') {
                return $this->withdrawFlexi($request, $wallet, $locked, $requestedAmount);
            }

            // Target and completed plans: plain withdrawal, no tax adjustment.
            return $this->withdrawPlain($request, $wallet, $locked, $requestedAmount);
        });
    }

    /**
     * Must be called inside withdraw()'s transaction with both rows locked.
     */
    private function withdrawFixedEarly(Request $request, User $wallet, SavingsPlan $plan)
    {
        // Early withdrawal forfeits all accrued interest. saved_amount holds
        // only the principal (interest is paid at maturity), so the payout is
        // the principal minus the early-withdrawal penalty.
        $principal = (float) $plan->saved_amount;
        $penaltyRate = $this->settings->get('fixed_early_withdrawal_penalty_rate', 1.5) / 100;
        $penalty = round($principal * $penaltyRate, 2);
        $payout = round($principal - $penalty, 2);

        if ($payout <= 0) {
            throw ValidationException::withMessages([
                'plan' => ['This plan has no withdrawable balance after penalty.'],
            ]);
        }

        $balanceBefore = (float) $wallet->ngn_balance;
        $balanceAfter = round($balanceBefore + $payout, 2);
        $wallet->forceFill(['ngn_balance' => $balanceAfter])->save();

        $plan->forceFill([
            'saved_amount' => 0,
            'status' => 'withdrawn',
            'completed_at' => now(),
        ])->save();

        $penaltyPercent = rtrim(rtrim(number_format($penaltyRate * 100, 2), '0'), '.');

        $this->ledger->record(
            $wallet, 'credit', $payout, $balanceBefore, $balanceAfter,
            "Early withdrawal from {$plan->title} (interest forfeited, {$penaltyPercent}% penalty)",
            fee: $penalty, request: $request,
        );

        ActivityLogger::log(
            userId: $wallet->id,
            action: 'savings_early_withdrawal',
            description: "Early Fixed withdrawal: ₦{$payout} paid out (principal ₦{$principal}, penalty ₦{$penalty}), interest forfeited",
            request: $request,
            metadata: ['plan_id' => $plan->id, 'principal' => $principal, 'penalty' => $penalty, 'payout' => $payout],
        );

        return response()->json([
            'message' => "Plan withdrawn early. Interest was forfeited and a {$penaltyPercent}% penalty applied.",
            'plan' => $plan->fresh(),
            'principal' => $principal,
            'penalty' => $penalty,
            'payout' => $payout,
            'new_wallet_balance' => $wallet->ngn_balance,
        ]);
    }

    /**
     * Must be called inside withdraw()'s transaction with both rows locked.
     */
    private function withdrawFlexi(Request $request, User $wallet, SavingsPlan $plan, ?float $requestedAmount)
    {
        $withdrawAmount = $requestedAmount ?? (float) $plan->saved_amount;

        if ($withdrawAmount > (float) $plan->saved_amount) {
            throw ValidationException::withMessages([
                'amount' => ['Withdrawal amount exceeds available balance.'],
            ]);
        }

        if ($withdrawAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Nothing available to withdraw.'],
            ]);
        }

        // Interest is withdrawn first; anything beyond it is principal.
        $interestPortion = min((float) $plan->interest_earned, $withdrawAmount);

        $taxRate = $this->settings->get('withholding_tax_rate', 10.0) / 100;
        $tax = $plan->interest_disabled ? 0.0 : round($interestPortion * $taxRate, 2);
        $payout = round($withdrawAmount - $tax, 2);

        $balanceBefore = (float) $wallet->ngn_balance;
        $balanceAfter = round($balanceBefore + $payout, 2);
        $wallet->forceFill(['ngn_balance' => $balanceAfter])->save();

        $newSavedAmount = round((float) $plan->saved_amount - $withdrawAmount, 2);
        $newInterestEarned = max(0, round((float) $plan->interest_earned - $interestPortion, 2));

        $plan->forceFill([
            'saved_amount' => $newSavedAmount,
            'interest_earned' => $newInterestEarned,
        ])->save();

        if ($newSavedAmount <= 0) {
            $plan->forceFill([
                'status' => 'withdrawn',
                'completed_at' => now(),
                'auto_debit' => false,
            ])->save();
        }

        $this->ledger->record(
            $wallet, 'credit', $payout, $balanceBefore, $balanceAfter,
            "Withdrawal from {$plan->title}" . ($tax > 0 ? " (₦{$tax} withholding tax on interest)" : ''),
            fee: $tax, request: $request,
        );

        ActivityLogger::log(
            userId: $wallet->id,
            action: 'savings_withdrawal',
            description: "₦{$withdrawAmount} withdrawn from '{$plan->title}' (₦{$interestPortion} interest, ₦{$tax} tax withheld)",
            request: $request,
            metadata: ['plan_id' => $plan->id, 'amount' => $withdrawAmount, 'interest_portion' => $interestPortion, 'tax' => $tax],
        );

        return response()->json([
            'message' => 'Withdrawal successful.',
            'plan' => $plan->fresh(),
            'withdrawn' => $withdrawAmount,
            'tax_withheld' => $tax,
            'payout' => $payout,
            'new_wallet_balance' => $wallet->ngn_balance,
        ]);
    }

    /**
     * Must be called inside withdraw()'s transaction with both rows locked.
     */
    private function withdrawPlain(Request $request, User $wallet, SavingsPlan $plan, ?float $requestedAmount)
    {
        $withdrawAmount = $requestedAmount ?? (float) $plan->saved_amount;

        if ($withdrawAmount > (float) $plan->saved_amount) {
            throw ValidationException::withMessages([
                'amount' => ['Withdrawal amount exceeds available balance.'],
            ]);
        }

        if ($withdrawAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Nothing available to withdraw.'],
            ]);
        }

        $balanceBefore = (float) $wallet->ngn_balance;
        $balanceAfter = round($balanceBefore + $withdrawAmount, 2);
        $wallet->forceFill(['ngn_balance' => $balanceAfter])->save();

        $newSavedAmount = round((float) $plan->saved_amount - $withdrawAmount, 2);
        $plan->forceFill(['saved_amount' => $newSavedAmount])->save();

        if ($newSavedAmount <= 0) {
            $plan->forceFill([
                'status' => 'withdrawn',
                'completed_at' => now(),
                'auto_debit' => false,
            ])->save();
        }

        $this->ledger->record(
            $wallet, 'credit', $withdrawAmount, $balanceBefore, $balanceAfter,
            "Withdrawal from {$plan->title}", request: $request,
        );

        ActivityLogger::log(
            userId: $wallet->id,
            action: 'savings_withdrawal',
            description: "₦{$withdrawAmount} withdrawn from '{$plan->title}'",
            request: $request,
            metadata: ['plan_id' => $plan->id, 'amount' => $withdrawAmount],
        );

        return response()->json([
            'message' => 'Withdrawal successful.',
            'plan' => $plan->fresh(),
            'new_wallet_balance' => $wallet->ngn_balance,
        ]);
    }

    public function topUp(TopUpSavingsRequest $request, SavingsPlan $plan)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        if ((int) $plan->user_id !== (int) $user->id) {
            abort(403);
        }

        $amount = round((float) $data['amount'], 2);

        return DB::transaction(function () use ($request, $user, $plan, $amount) {
            $wallet = $this->lockUser($user);
            $locked = $this->lockPlan($plan);

            if ($locked->status !== 'active') {
                throw ValidationException::withMessages([
                    'plan' => ['This plan cannot be topped up.'],
                ]);
            }

            // Fixed plans are a locked lump sum for a fixed tenure; topping up
            // mid-cycle would break the interest calculation.
            if ($locked->type === 'fixed') {
                throw ValidationException::withMessages([
                    'plan' => ['Fixed savings plans cannot be topped up. Consider creating a new plan instead.'],
                ]);
            }

            if ((float) $wallet->ngn_balance < $amount) {
                throw ValidationException::withMessages([
                    'amount' => ['Insufficient wallet balance.'],
                ]);
            }

            $balanceBefore = (float) $wallet->ngn_balance;
            $balanceAfter = round($balanceBefore - $amount, 2);
            $wallet->forceFill(['ngn_balance' => $balanceAfter])->save();

            $newSavedAmount = round((float) $locked->saved_amount + $amount, 2);
            $locked->forceFill(['saved_amount' => $newSavedAmount])->save();

            // A Target plan that reaches its goal through a top-up completes
            // the same way a scheduled contribution would.
            if ($locked->type === 'target' && $newSavedAmount >= (float) $locked->target_amount) {
                $locked->forceFill([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'auto_debit' => false,
                ])->save();
            }

            $this->ledger->record($wallet, 'debit', $amount, $balanceBefore, $balanceAfter, "Top-up: {$locked->title}", request: $request);

            ActivityLogger::log(
                userId: $wallet->id,
                action: 'savings_topup',
                description: "₦{$amount} manually added to '{$locked->title}'",
                request: $request,
                metadata: ['plan_id' => $locked->id, 'amount' => $amount, 'new_saved_amount' => $newSavedAmount],
            );

            return response()->json([
                'message' => 'Top-up successful.',
                'plan' => $locked->fresh(),
                'new_wallet_balance' => $wallet->ngn_balance,
            ]);
        });
    }

    private function lockUser(User $user): User
    {
        return User::whereKey($user->id)->lockForUpdate()->firstOrFail();
    }

    private function lockPlan(SavingsPlan $plan): SavingsPlan
    {
        return SavingsPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
    }
}