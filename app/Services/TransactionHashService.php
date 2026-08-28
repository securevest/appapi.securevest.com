<?php

namespace App\Services;

use App\Models\Transaction;

class TransactionHashService
{
    /**
     * Computes this transaction's hash, chained to the previous transaction's
     * hash (per-user, per-currency chain) — so any edit to any historical
     * row invalidates every hash after it.
     */
    public function computeHash(Transaction $transaction, ?string $previousHash): string
    {
        $payload = implode('|', [
            $previousHash ?? 'GENESIS',
            $transaction->reference,
            $transaction->user_id,
            $transaction->type,
            $transaction->currency,
            $transaction->amount,
            $transaction->ngn_balance_after,
            $transaction->usd_balance_after,
            $transaction->created_at?->toIso8601String(),
        ]);

        return hash_hmac('sha256', $payload, config('app.key'));
    }

    /**
     * Call this right after creating a transaction — fetches the user's
     * previous transaction (if any), computes this one's hash chained to
     * it, and saves both previous_hash and hash on the new row.
     */
    public function chainAndSave(Transaction $transaction): void
    {
        // lockForUpdate() forces a "current read" instead of a stale
        // REPEATABLE-READ snapshot — critical here, since without it this
        // SELECT can return outdated data even after waiting on the
        // user-row lock elsewhere in the same request.
        $previous = Transaction::where('user_id', $transaction->user_id)
            ->where('id', '!=', $transaction->id)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $previousHash = $previous?->hash;
        $hash = $this->computeHash($transaction, $previousHash);

        $transaction->forceFill([
            'previous_hash' => $previousHash,
            'hash' => $hash,
        ])->save();
    }

    /**
     * Verifies the entire chain for one user — recomputes every hash from
     * scratch and confirms it matches what's stored, and that each row's
     * previous_hash actually matches the prior row's hash. Returns a list
     * of transaction IDs where the chain breaks, if any.
     */
    public function verifyChainForUser(int $userId): array
    {
        $transactions = Transaction::where('user_id', $userId)
            ->orderBy('id')
            ->get();

        $brokenAt = [];
        $expectedPreviousHash = null;

        foreach ($transactions as $transaction) {
            $recomputed = $this->computeHash($transaction, $expectedPreviousHash);

            if ($transaction->previous_hash !== $expectedPreviousHash || $transaction->hash !== $recomputed) {
                $brokenAt[] = $transaction->id;
            }

            $expectedPreviousHash = $transaction->hash;
        }

        return $brokenAt;
    }
}