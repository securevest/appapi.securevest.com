<?php

namespace App\Http\Controllers;

use App\Http\Requests\Savings\CreateSavingsPlanRequest;
use App\Http\Requests\Savings\TopUpSavingsRequest;
use App\Http\Requests\Savings\WithdrawSavingsRequest;
use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\ActivityLogger;
use App\Services\SavingsSettingsService;
use App\Services\TransactionHashService;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;


class SavingsController extends Controller
{

    use VerifiesPin;

    public function __construct(private SavingsSettingsService $settings) {}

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

    private function createFixed(Request $request, $user, array $data)
    {
        
        $principal = (float) $data['principal_amount'];
        $tenureDays = (int) $data['tenure_days'];
        $disableInterest = (bool) ($data['disable_interest'] ?? false);
        $rate = $disableInterest ? 0.0 : $this->rateForTenure($tenureDays);

        if ($user->ngn_balance < $principal) {
            throw ValidationException::withMessages([
                'principal_amount' => ['Insufficient wallet balance.'],
            ]);
        }

        $plan = DB::transaction(function () use ($request, $user, $data, $principal, $tenureDays, $rate, $disableInterest) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore - $principal;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $plan = SavingsPlan::create([
                'user_id' => $user->id,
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

            $this->recordDebit($request, $user, $balanceBefore, $balanceAfter, $principal, "Fixed savings: {$data['title']}", $plan);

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

    private function createTarget($user, array $data)
    {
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

    private function createFlexi(Request $request, $user, array $data)
    {
        $startingAmount = (float) $data['starting_amount'];
        $halal = (bool) ($data['halal_option'] ?? false);
        $autoSaveEnabled = (bool) ($data['auto_save_enabled'] ?? false);

        if ($user->ngn_balance < $startingAmount) {
            throw ValidationException::withMessages([
                'starting_amount' => ['Insufficient wallet balance.'],
            ]);
        }

        $plan = DB::transaction(function () use ($request, $user, $data, $startingAmount, $halal, $autoSaveEnabled) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore - $startingAmount;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $plan = SavingsPlan::create([
                'user_id' => $user->id,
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

            $this->recordDebit($request, $user, $balanceBefore, $balanceAfter, $startingAmount, "Flexi savings: {$data['title']}", $plan);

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

    private function recordDebit(Request $request, $user, $balanceBefore, $balanceAfter, $amount, $narration, SavingsPlan $plan): void
    {
        $category = TransactionCategory::where('slug', 'savings')->first();
        $reference = 'SAV-' . Str::upper(Str::random(12));

        $txn = Transaction::create([
            'reference' => $reference,
            'user_id' => $user->id,
            'transaction_category_id' => $category?->id,
            'type' => 'debit',
            'channel' => 'app',
            'currency' => 'NGN',
            'amount' => $amount,
            'fee' => 0,
            'total_amount' => $amount,
            'ngn_balance_before' => $balanceBefore,
            'ngn_balance_after' => $balanceAfter,
            'usd_balance_before' => $user->usd_balance,
            'usd_balance_after' => $user->usd_balance,
            'status' => 'successful',
            'initiated_at' => now(),
            'completed_at' => now(),
            'provider' => 'internal_wallet_transfer',
            'narration' => $narration,
            'ip_address' => $request->ip(),
        ]);

        app(TransactionHashService::class)->chainAndSave($txn);
    }

    public function withdraw(WithdrawSavingsRequest $request, SavingsPlan $plan)
    {

        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        if ($plan->user_id !== $user->id) {
            abort(403);
        }

        if ($plan->status !== 'active' && $plan->status !== 'completed') {
            throw ValidationException::withMessages([
                'plan' => ['This plan cannot be withdrawn from.'],
            ]);
        }

        $requestedAmount = $request->validated()['amount'] ?? null;
        $isEarlyFixedWithdrawal = $plan->type === 'fixed' && $plan->status === 'active';

        if ($isEarlyFixedWithdrawal) {
            return $this->withdrawFixedEarly($request, $user, $plan);
        }

        if ($plan->type === 'flexi') {
            return $this->withdrawFlexi($request, $user, $plan, $requestedAmount);
        }

        // Target and matured/completed Fixed plans — plain withdrawal, no tax adjustment.
        $withdrawAmount = $requestedAmount !== null ? (float) $requestedAmount : (float) $plan->saved_amount;

        if ($withdrawAmount > $plan->saved_amount) {
            throw ValidationException::withMessages([
                'amount' => ['Withdrawal amount exceeds available balance.'],
            ]);
        }

        if ($withdrawAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Nothing available to withdraw.'],
            ]);
        }

        return $this->executeWithdrawal($request, $user, $plan, $withdrawAmount, "Withdrawal from {$plan->title}");
    }

    private function withdrawFixedEarly(Request $request, $user, SavingsPlan $plan)
    {
        // Early withdrawal forfeits all accrued interest — the plan's
        // saved_amount currently only ever holds the principal (interest is
        // paid out separately at maturity), so this simply returns the
        // principal minus a 1.5% early-withdrawal penalty.
        $principal = (float) $plan->saved_amount;
        $penaltyRate = $this->settings->get('fixed_early_withdrawal_penalty_rate', 1.5) / 100;
        $penalty = round($principal * $penaltyRate, 2);
        $payout = $principal - $penalty;

        if ($payout <= 0) {
            throw ValidationException::withMessages([
                'plan' => ['This plan has no withdrawable balance after penalty.'],
            ]);
        }

        return DB::transaction(function () use ($request, $user, $plan, $payout, $penalty, $principal) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore + $payout;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $plan->forceFill([
                'saved_amount' => 0,
                'status' => 'withdrawn',
                'completed_at' => now(),
            ])->save();

            $category = TransactionCategory::where('slug', 'savings')->first();
            $txn = Transaction::create([
                'reference' => 'SAV-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $payout,
                'fee' => $penalty,
                'total_amount' => $payout,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Early withdrawal from {$plan->title} (interest forfeited, 1.5% penalty)",
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            ActivityLogger::log(
                userId: $user->id,
                action: 'savings_early_withdrawal',
                description: "Early Fixed withdrawal: ₦{$payout} paid out (principal ₦{$principal}, penalty ₦{$penalty}), interest forfeited",
                request: $request,
                metadata: ['plan_id' => $plan->id, 'principal' => $principal, 'penalty' => $penalty, 'payout' => $payout],
            );

            return response()->json([
                'message' => 'Plan withdrawn early. Interest was forfeited and a 1.5% penalty applied.',
                'plan' => $plan->fresh(),
                'principal' => $principal,
                'penalty' => $penalty,
                'payout' => $payout,
                'new_wallet_balance' => $user->fresh()->ngn_balance,
            ]);
        });
    }

    private function withdrawFlexi(Request $request, $user, SavingsPlan $plan, ?float $requestedAmount)
    {
        $withdrawAmount = $requestedAmount !== null ? $requestedAmount : (float) $plan->saved_amount;

        if ($withdrawAmount > $plan->saved_amount) {
            throw ValidationException::withMessages([
                'amount' => ['Withdrawal amount exceeds available balance.'],
            ]);
        }

        if ($withdrawAmount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Nothing available to withdraw.'],
            ]);
        }

        // Determine how much of this withdrawal is interest vs. principal.
        // interest_earned tracks total interest ever accrued on the plan —
        // withdrawing up to that amount is treated as withdrawing interest
        // first; anything beyond is principal.
        $interestAvailable = min((float) $plan->interest_earned, $withdrawAmount);
        $interestPortion = $interestAvailable;
        $principalPortion = $withdrawAmount - $interestPortion;

        $taxRate = $this->settings->get('withholding_tax_rate', 10.0) / 100;
        $tax = $plan->interest_disabled ? 0.0 : round($interestPortion * $taxRate, 2);
        $payout = $withdrawAmount - $tax;

        return DB::transaction(function () use ($request, $user, $plan, $withdrawAmount, $interestPortion, $tax, $payout) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore + $payout;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $newSavedAmount = $plan->saved_amount - $withdrawAmount;
            $newInterestEarned = max(0, $plan->interest_earned - $interestPortion);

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

            $category = TransactionCategory::where('slug', 'savings')->first();
            $txn = Transaction::create([
                'reference' => 'SAV-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $payout,
                'fee' => $tax,
                'total_amount' => $payout,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Withdrawal from {$plan->title}" . ($tax > 0 ? " (₦{$tax} withholding tax on interest)" : ''),
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            ActivityLogger::log(
                userId: $user->id,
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
                'new_wallet_balance' => $user->fresh()->ngn_balance,
            ]);
        });
    }

    private function executeWithdrawal(Request $request, $user, SavingsPlan $plan, float $withdrawAmount, string $narration)
    {
        return DB::transaction(function () use ($request, $user, $plan, $withdrawAmount, $narration) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore + $withdrawAmount;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $newSavedAmount = $plan->saved_amount - $withdrawAmount;
            $plan->forceFill(['saved_amount' => $newSavedAmount])->save();

            if ($newSavedAmount <= 0) {
                $plan->forceFill([
                    'status' => 'withdrawn',
                    'completed_at' => now(),
                    'auto_debit' => false,
                ])->save();
            }

            $category = TransactionCategory::where('slug', 'savings')->first();
            $txn = Transaction::create([
                'reference' => 'SAV-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $withdrawAmount,
                'fee' => 0,
                'total_amount' => $withdrawAmount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => $narration,
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            ActivityLogger::log(
                userId: $user->id,
                action: 'savings_withdrawal',
                description: "₦{$withdrawAmount} withdrawn from '{$plan->title}'",
                request: $request,
                metadata: ['plan_id' => $plan->id, 'amount' => $withdrawAmount],
            );

            return response()->json([
                'message' => 'Withdrawal successful.',
                'plan' => $plan->fresh(),
                'new_wallet_balance' => $user->fresh()->ngn_balance,
            ]);
        });
    }

    public function topUp(TopUpSavingsRequest $request, SavingsPlan $plan)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        if ($plan->user_id !== $user->id) {
            abort(403);
        }

        if ($plan->status !== 'active') {
            throw ValidationException::withMessages([
                'plan' => ['This plan cannot be topped up.'],
            ]);
        }

        // Fixed plans are a locked lump sum for a fixed tenure — topping up
        // mid-cycle would break the interest calculation, so it's not allowed.
        // Only Target and Flexi support manual top-ups.
        if ($plan->type === 'fixed') {
            throw ValidationException::withMessages([
                'plan' => ['Fixed savings plans cannot be topped up. Consider creating a new plan instead.'],
            ]);
        }

        $amount = (float) $data['amount'];

        if ($user->ngn_balance < $amount) {
            throw ValidationException::withMessages([
                'amount' => ['Insufficient wallet balance.'],
            ]);
        }

        return DB::transaction(function () use ($request, $user, $plan, $amount) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore - $amount;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $newSavedAmount = $plan->saved_amount + $amount;
            $plan->forceFill(['saved_amount' => $newSavedAmount])->save();

            // Target plans that hit their goal via a manual top-up should
            // complete the same way a scheduled contribution would.
            if ($plan->type === 'target' && $newSavedAmount >= $plan->target_amount) {
                $plan->forceFill([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'auto_debit' => false,
                ])->save();
            }

            $category = TransactionCategory::where('slug', 'savings')->first();
            $txn = Transaction::create([
                'reference' => 'SAV-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Top-up: {$plan->title}",
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            ActivityLogger::log(
                userId: $user->id,
                action: 'savings_topup',
                description: "₦{$amount} manually added to '{$plan->title}'",
                request: $request,
                metadata: ['plan_id' => $plan->id, 'amount' => $amount, 'new_saved_amount' => $newSavedAmount],
            );

            return response()->json([
                'message' => 'Top-up successful.',
                'plan' => $plan->fresh(),
                'new_wallet_balance' => $user->fresh()->ngn_balance,
            ]);
        });
    }


}