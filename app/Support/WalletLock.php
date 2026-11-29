<?php

namespace App\Support;

use App\Exceptions\WalletBusyException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * ONE lock per customer for EVERY money operation that calls VFD: savings,
 * withdrawals, transfers, bills. A VFD call can take several seconds, longer
 * than a database row lock should be held, so this cache lock (Redis in
 * production) keeps two operations on the same customer from overlapping.
 *
 * Database row locks are still used inside each step for the balance changes.
 *
 *   try {
 *       return WalletLock::run($user->id, fn () => ...);
 *   } catch (WalletBusyException $e) {
 *       return response()->json(['message' => $e->getMessage()], 429);
 *   }
 */
class WalletLock
{
    public static function key(int $userId): string
    {
        return 'wallet_ops:' . $userId;
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function run(int $userId, callable $callback, int $seconds = 120): mixed
    {
        try {
            $lock = Cache::lock(self::key($userId), $seconds);
            $acquired = $lock->get();
        } catch (\Throwable $e) {
            // Without a working lock store, refuse rather than risk two
            // operations running on one balance at once.
            Log::error('WalletLock: lock store unavailable, refusing money operation', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            throw new WalletBusyException('Service temporarily unavailable. Please try again shortly.');
        }

        if (!$acquired) {
            Log::info('WalletLock: busy', ['user_id' => $userId]);

            throw new WalletBusyException('Another transaction is in progress. Please wait a moment and try again.');
        }

        try {
            return $callback();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
                Log::warning('WalletLock: release failed (the lock will expire on its own)', [
                    'user_id' => $userId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}