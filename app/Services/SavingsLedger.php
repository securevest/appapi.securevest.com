<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Writes the wallet ledger entry for every savings money movement and
 * chains its hash. One place, so every savings flow records the same way.
 *
 * Call it inside the same DB transaction that changes the wallet balance,
 * after locking the user row.
 */
class SavingsLedger
{
    private ?int $categoryId = null;
    private bool $categoryLoaded = false;

    public function __construct(private TransactionHashService $hashes) {}

    public function record(
        User $user,
        string $type,          // 'credit' (to wallet) or 'debit' (from wallet)
        float $amount,
        float $balanceBefore,
        float $balanceAfter,
        string $narration,
        float $fee = 0,
        ?Request $request = null,
    ): Transaction {
        $transaction = Transaction::create([
            'reference' => 'SAV-' . Str::upper(Str::random(12)),
            'user_id' => $user->id,
            'transaction_category_id' => $this->categoryId(),
            'type' => $type,
            'channel' => 'app',
            'currency' => 'NGN',
            'amount' => $amount,
            'fee' => $fee,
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
            'ip_address' => $request?->ip(),
        ]);

        $this->hashes->chainAndSave($transaction);

        return $transaction;
    }

    private function categoryId(): ?int
    {
        if (!$this->categoryLoaded) {
            $this->categoryId = TransactionCategory::where('slug', 'savings')->value('id');
            $this->categoryLoaded = true;
        }

        return $this->categoryId;
    }
}