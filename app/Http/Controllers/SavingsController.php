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
use App\Services\SavingsSettingsService;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;

/**
 * Every money movement goes through SavingsFunding: WalletLock, a reserved
 * movement, the real VFD transfer (customer account <-> corporate account),
 * then the plan or wallet is credited. Responses:
 *   completed -> success      reserved -> 202 processing      reversed -> 422
 */
class SavingsController extends Controller
{
    use VerifiesPin;

    public function __construct(
        private SavingsSettingsService $settings,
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

    /**
     * The rates and limits the app shows before a plan is created, straight
     * from what finance set in Settings, so the app's sums match what the
     * server will pay.
     */
    public function rates()
    {
        $tiers = [
            [7, 60, 'fixed_tier_1_rate', 15.0],
            [61, 180, 'fixed_tier_2_rate', 16.0],
            [181, 364, 'fixed_tier_3_rate', 17.0],
            [365, 1000, 'fixed_tier_4_rate', 18.0],
        ];

        return response()->json([
            'fixed_tiers' => array_map(fn ($t) => [
                'min_days' => $t[0],
                'max_days' => $t[1],
                'rate' => $this->settings->get($t[2], $t[3]),
            ], $tiers),
            'flexi_rate' => $this->settings->get('flexi_interest_rate', 15.0),
            'withholding_tax_rate' => $this->settings->get('withholding_tax_rate', 10.0),
            'early_withdrawal_penalty_rate' => $this->settings->get('fixed_early_withdrawal_penalty_rate', 0.0),
            'fixed_min_amount' => $this->settings->get('fixed_min_amount', 5000.0),
            'target_min_amount' => $this->settings->get('target_min_amount', 1000.0),
            'flexi_min_amount' => $this->settings->get('flexi_min_amount', 0.0),
        ]);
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

        return $this->fundIn(
            $request, $user, 'create_fixed', $principal,
            [
                'title' => $data['title'],
                'interest_rate' => $rate,
                'interest_disabled' => $disableInterest,
                'tenure_days' => $tenureDays,
                'auto_renew' => (bool) ($data['auto_renew'] ?? false),
            ],
            null, "Fixed savings: {$data['title']}", 'principal_amount', 'Fixed savings plan created.', 201,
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

        return $this->fundIn(
            $request, $user, 'create_flexi', $startingAmount,
            [
                'title' => $data['title'],
                'interest_rate' => $this->settings->get('flexi_interest_rate', 15.0),
                'interest_disabled' => $halal,
                'auto_debit' => $autoSaveEnabled,
                'frequency' => $autoSaveEnabled ? ($data['auto_save_frequency'] ?? null) : null,
                'contribution_amount' => $autoSaveEnabled ? ($data['auto_save_amount'] ?? null) : null,
            ],
            null, "Flexi savings: {$data['title']}", 'starting_amount', 'Flexi savings plan created.', 201,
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

        return $this->fundIn(
            $request, $user, 'top_up', round((float) $data['amount'], 2),
            [], $plan->id, "Top-up: {$plan->title}", 'amount', 'Top-up successful.', 200,
        );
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

        try {
            $movement = $this->funding->withdraw($user, $plan->id, $requestedAmount, $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        $wallet = (float) $user->fresh()->ngn_balance;
        $payload = $movement->payload ?? [];

        return match ($movement->status) {
            SavingsMovement::COMPLETED => response()->json([
                'message' => $payload['message'] ?? 'Withdrawal successful.',
                'status' => 'completed',
                'plan' => $movement->plan?->fresh(),
                'new_wallet_balance' => $wallet,
            ] + ($payload['response'] ?? [])),

            SavingsMovement::REVERSED => response()->json([
                'message' => "We couldn't send the money from your savings, so your savings are unchanged. Please try again.",
                'status' => 'failed',
                'plan' => $movement->plan?->fresh(),
                'new_wallet_balance' => $wallet,
            ], 422),

            default => response()->json([
                'message' => "Processing. Your withdrawal will reach your wallet as soon as the bank confirms, usually within a few minutes.",
                'status' => 'processing',
                'reference' => $movement->reference,
                'plan' => $movement->plan?->fresh(),
                'new_wallet_balance' => $wallet,
            ] + ($payload['response'] ?? []), 202),
        };
    }

    /** Money into savings, turned into a response. */
    private function fundIn(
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
}
