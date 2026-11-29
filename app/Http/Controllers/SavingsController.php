<?php

namespace App\Http\Controllers;

use App\Exceptions\WalletBusyException;
use App\Http\Requests\Savings\CreateSavingsPlanRequest;
use App\Http\Requests\Savings\TopUpSavingsRequest;
use App\Http\Requests\Savings\WithdrawSavingsRequest;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SavingsFunding;
use App\Services\SavingsLedger;
use App\Services\SavingsSettingsService;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money INTO savings (Fixed and Flexi creation, top-ups) goes through
 * SavingsFunding: WalletLock, wallet reserved, VFD moves the money to the
 * corporate account, then the plan is credited.
 *
 * Money OUT (withdrawals) still uses row locks only: user row, then plan row,
 * re-check, change, ledger entry, in one DB transaction. It moves to VFD in
 * the next piece; keep VFD_ENABLED=false until then.
 */
class SavingsController extends Controller
{
    use VerifiesPin;

    public function __construct(
        private SavingsSettingsService $settings,
        private SavingsLedger $ledger,
        private SavingsFunding $funding,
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

        return $this->fund(
            $request,
            $user,
            'create_fixed',
            $principal,
            [
                'title' => $data['title'],
                'interest_rate' => $rate,
                'interest_disabled' => $disableInterest,
                'tenure_days' => $tenureDays,
                'auto_renew' => (bool) ($data['auto_renew'] ?? false),
            ],
            null,
            "Fixed savings: {$data['title']}",
            'principal_amount',
            'Fixed savings plan created.',
            201,
        );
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

        return $this->fund(
            $request,
            $user,
            'create_flexi',
            $startingAmount,
            [
                'title' => $data['title'],
                'interest_rate' => $this->settings->get('flexi_interest_rate', 15.0),
                'interest_disabled' => $halal,
                'auto_debit' => $autoSaveEnabled,
                'frequency' => $autoSaveEnabled ? ($data['auto_save_frequency'] ?? null) : null,
                'contribution_amount' => $autoSaveEnabled ? ($data['auto_save_amount'] ?? null) : null,
            ],
            null,
            "Flexi savings: {$data['title']}",
            'starting_amount',
            'Flexi savings plan created.',
            201,
        );
    }

    public function topUp(TopUpSavingsRequest $request, SavingsPlan $plan)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        if ((int) $plan->user_id !== (int) $user->id) {
            abort(403);
        }

        return $this->fund(
            $request,
            $user,
            'top_up',
            round((float) $data['amount'], 2),
            [],
            $plan->id,
            "Top-up: {$plan->title}",
            'amount',
            'Top-up successful.',
            200,
        );
    }

    /**
     * Runs a money-into-savings operation and turns the result into a response:
     *   completed -> success (201 or 200)
     *   reserved  -> 202 processing (finished by the settlement job)
     *   reversed  -> 422, amount returned to the wallet
     */
    private function fund(
        Request $request,
        User $user,
        string $operation,
        float $amount,
        array $payload,
        ?int $planId,
        string $narration,
        string $field,
        string $successMessage,
        int $successStatus,
    ) {
        try {
            $movement = $this->funding->start($user, $operation, $amount, $payload, $planId, $narration, $request, $field);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        $wallet = (float) $user->fresh()->ngn_balance;

        return match ($movement->status) {
            SavingsMovement::COMPLETED => response()->json([
                'message' => $successMessage,
                'status' => 'completed',
                'plan' => $movement->plan?->fresh(),
                'new_wallet_balance' => $wallet,
            ], $successStatus),

            SavingsMovement::REVERSED => response()->json([
                'message' => "We couldn't move the money into your savings, so the full amount has been returned to your wallet. Please try again.",
                'status' => 'failed',
                'new_wallet_balance' => $wallet,
            ], 422),

            default => response()->json([
                'message' => "Processing. We'll add it to your savings as soon as the bank confirms, usually within a few minutes.",
                'status' => 'processing',
                'reference' => $movement->reference,
                'new_wallet_balance' => $wallet,
            ], 202),
        };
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

    private function lockUser(User $user): User
    {
        return User::whereKey($user->id)->lockForUpdate()->firstOrFail();
    }

    private function lockPlan(SavingsPlan $plan): SavingsPlan
    {
        return SavingsPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
    }
}