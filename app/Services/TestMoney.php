<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Credits pretend money to a test account. Written to the ledger like any
 * other credit (hash-chained), so the balance check stays happy.
 */
class TestMoney
{
    public function __construct(private TransactionHashService $hashService) {}

    /** Returns the new balance. */
    public function credit(User $user, float $amount, string $currency, ?Request $request = null): string
    {
        $field = $currency === 'USD' ? 'usd_balance' : 'ngn_balance';
        $category = TransactionCategory::where('slug', 'funding')->first();

        $result = DB::transaction(function () use ($user, $amount, $currency, $field, $category, $request) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $before = (string) $locked->{$field};
            $after = bcadd($before, number_format($amount, 2, '.', ''), 2);

            $locked->forceFill([$field => $after])->save();

            $tx = Transaction::create([
                'reference' => 'TEST-CREDIT-' . strtoupper(str()->random(10)),
                'user_id' => $locked->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'api',
                'currency' => $currency,
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $currency === 'NGN' ? $before : $locked->ngn_balance,
                'ngn_balance_after' => $currency === 'NGN' ? $after : $locked->ngn_balance,
                'usd_balance_before' => $currency === 'USD' ? $before : $locked->usd_balance,
                'usd_balance_after' => $currency === 'USD' ? $after : $locked->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'test_money',
                'narration' => 'Test money',
                'ip_address' => $request?->ip(),
            ]);

            $this->hashService->chainAndSave($tx);

            return [$after, $tx];
        });

        [$after, $tx] = $result;

        ActivityLogger::log(
            userId: $user->id,
            action: 'test_money_added',
            description: "Test money: {$currency} " . number_format($amount, 2) . ' added',
            request: $request,
            subject: $tx,
        );

        return $after;
    }
}
