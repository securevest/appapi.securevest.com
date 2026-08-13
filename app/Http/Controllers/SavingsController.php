<?php

namespace App\Http\Controllers;

use App\Http\Requests\Savings\CreateSavingsPlanRequest;
use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\ActivityLogger;
use App\Services\TransactionHashService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SavingsController extends Controller
{
    // Placeholder tiered rates for Fixed — mirrors the Flutter-side
    // kFixedSavingsTiers table. Kept server-side too since the client
    // must never be trusted to supply its own rate.
    private const FIXED_TIERS = [
        ['min' => 7, 'max' => 60, 'rate' => 15.0],
        ['min' => 61, 'max' => 180, 'rate' => 16.0],
        ['min' => 181, 'max' => 364, 'rate' => 17.0],
        ['min' => 365, 'max' => 1000, 'rate' => 18.0],
    ];

    private const FLEXI_RATE = 15.0;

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

        return match ($data['type']) {
            'fixed' => $this->createFixed($request, $user, $data),
            'target' => $this->createTarget($user, $data),
            'flexi' => $this->createFlexi($request, $user, $data),
        };
    }

    private function rateForTenure(int $days): float
    {
        foreach (self::FIXED_TIERS as $tier) {
            if ($days >= $tier['min'] && $days <= $tier['max']) {
                return $tier['rate'];
            }
        }
        return self::FIXED_TIERS[0]['rate'];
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
        $startingAmount = (float) ($data['starting_amount'] ?? 0);
        $halal = (bool) ($data['halal_option'] ?? false);
        $autoSaveEnabled = (bool) ($data['auto_save_enabled'] ?? false);

        if ($startingAmount > 0 && $user->ngn_balance < $startingAmount) {
            throw ValidationException::withMessages([
                'starting_amount' => ['Insufficient wallet balance.'],
            ]);
        }

        $plan = DB::transaction(function () use ($request, $user, $data, $startingAmount, $halal, $autoSaveEnabled) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore - $startingAmount;

            if ($startingAmount > 0) {
                $user->forceFill(['ngn_balance' => $balanceAfter])->save();
            }

            $plan = SavingsPlan::create([
                'user_id' => $user->id,
                'type' => 'flexi',
                'title' => $data['title'],
                'currency' => 'NGN',
                'saved_amount' => $startingAmount,
                'interest_rate' => self::FLEXI_RATE,
                'interest_disabled' => $halal,
                'frequency' => $autoSaveEnabled ? ($data['auto_save_frequency'] ?? null) : null,
                'contribution_amount' => $autoSaveEnabled ? ($data['auto_save_amount'] ?? null) : null,
                'next_contribution_date' => $autoSaveEnabled ? now()->addDay()->toDateString() : null,
                'auto_debit' => $autoSaveEnabled,
                'status' => 'active',
            ]);

            if ($startingAmount > 0) {
                $this->recordDebit($request, $user, $balanceBefore, $balanceAfter, $startingAmount, "Flexi savings: {$data['title']}", $plan);
            }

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


}