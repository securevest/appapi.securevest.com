<?php

namespace App\Services;

use App\Models\User;
use App\Services\Vfd\VfdClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The naira balance the customer sees: live from their own VFD account.
 *
 *   source 'vfd'     VFD answered and nothing is waiting for the bank
 *   source 'wallet'  our record, because:
 *                      - a payment is still waiting for the bank (VFD has not
 *                        taken it yet, so its figure would look too high), or
 *                      - VFD is off, slow or unreachable, or
 *                      - the customer has no VFD account yet
 *
 * A VFD answer is kept for CACHE_SECONDS, so opening the app many times does
 * not call VFD each time. It is tied to the wallet figure it was read with:
 * any payment or deposit changes the wallet, so the next read asks VFD again
 * instead of showing a balance from before the payment. A difference with nothing in flight is logged once
 * an hour per customer; ReconciliationService raises the alerts and freezes.
 */
class WalletBalanceService
{
    public const CACHE_SECONDS = 20;
    public const VFD_TIMEOUT_SECONDS = 6;

    public function __construct(
        private VfdClient $vfd,
        private ReconciliationService $reconciliation,
    ) {}

    public static function cacheKey(int $userId): string
    {
        return "vfd_balance:{$userId}";
    }

    /** Call after any money movement so the next read is fresh. */
    public static function forget(int $userId): void
    {
        Cache::forget(self::cacheKey($userId));
    }

    public function forUser(User $user): array
    {
        // Always the stored figures as they are now, not a copy loaded earlier.
        $user = $user->fresh() ?? $user;

        $wallet = $this->money($user->ngn_balance);
        $base = [
            'wallet_balance' => (float) $wallet,
            'usd_balance' => (float) $user->usd_balance,
            'pending' => false,
        ];

        $account = (string) $user->vfd_account_number;

        if (!config('vfd.enabled') || $account === '') {
            return $base + ['ngn_balance' => (float) $wallet, 'source' => 'wallet', 'vfd_balance' => null];
        }

        if ($this->reconciliation->inFlight($user) !== []) {
            return ['pending' => true] + $base + ['ngn_balance' => (float) $wallet, 'source' => 'wallet', 'vfd_balance' => null];
        }

        $cached = Cache::get(self::cacheKey($user->id));
        $live = is_array($cached) && ($cached['wallet'] ?? null) === $wallet ? $cached['vfd'] : null;

        if ($live === null) {
            $enquiry = $this->vfd->accountEnquiry($account, self::VFD_TIMEOUT_SECONDS);

            if (!($enquiry['success'] ?? false)) {
                return $base + ['ngn_balance' => (float) $wallet, 'source' => 'wallet', 'vfd_balance' => null];
            }

            $live = $this->money($enquiry['account_balance']);
            Cache::put(self::cacheKey($user->id), ['wallet' => $wallet, 'vfd' => $live], self::CACHE_SECONDS);
        }

        if (bccomp($live, $wallet, 2) !== 0) {
            $this->logDifference($user, $wallet, $live);
        }

        return $base + ['ngn_balance' => (float) $live, 'source' => 'vfd', 'vfd_balance' => (float) $live];
    }

    private function logDifference(User $user, string $wallet, string $vfd): void
    {
        if (!Cache::add("vfd_balance_diff_logged:{$user->id}", true, now()->addHour())) {
            return;
        }

        Log::warning('Home balance: wallet differs from VFD with nothing in flight', [
            'user_id' => $user->id,
            'wallet' => $wallet,
            'vfd' => $vfd,
            'difference' => bcsub($vfd, $wallet, 2),
        ]);
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
