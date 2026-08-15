<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\TransactionHashService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DevToolsController extends Controller
{
    public function __construct(private TransactionHashService $hashService) {}

    public function creditUser(Request $request)
    {
        // Hard stop — this must never execute outside local/dev, no matter
        // how the route ends up wired or accidentally deployed.
        abort_unless(app()->environment(['local', 'development']), 404);

        $data = $request->validate([
            'username' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:1'],
            'currency' => ['nullable', 'in:NGN,USD'],
        ]);

        $currency = $data['currency'] ?? 'NGN';
        $balanceField = $currency === 'NGN' ? 'ngn_balance' : 'usd_balance';

        $user = User::where('username', 'olumides')->firstOrFail();
        $amount = (float) $data['amount'];

        $fundingCategory = TransactionCategory::where('slug', 'funding')->first();

        $transaction = DB::transaction(function () use ($user, $amount, $currency, $balanceField, $fundingCategory, $request) {
            $balanceBefore = $user->{$balanceField};
            $balanceAfter = $balanceBefore + $amount;

            $user->forceFill([$balanceField => $balanceAfter])->save();

            $transaction = Transaction::create([
                'reference' => 'DEV-CREDIT-' . strtoupper(str()->random(10)),
                'user_id' => $user->id,
                'transaction_category_id' => $fundingCategory?->id,
                'type' => 'credit',
                'channel' => 'api',
                'currency' => $currency,
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $currency === 'NGN' ? $balanceBefore : $user->ngn_balance,
                'ngn_balance_after' => $currency === 'NGN' ? $balanceAfter : $user->ngn_balance,
                'usd_balance_before' => $currency === 'USD' ? $balanceBefore : $user->usd_balance,
                'usd_balance_after' => $currency === 'USD' ? $balanceAfter : $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'dev_tools_manual_credit',
                'narration' => 'Manual dev credit for testing',
                'ip_address' => $request->ip(),
            ]);

            $this->hashService->chainAndSave($transaction);

            return $transaction;
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'dev_manual_credit',
            description: "Dev tools credited {$currency} {$amount} to @{$user->username}",
            request: $request,
            subject: $transaction,
        );

        return response()->json([
            'message' => "Credited {$currency} {$amount} to @{$user->username}.",
            'new_balance' => $user->fresh()->{$balanceField},
            // 'transaction' => $transaction,
        ]);
    }
}