<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\ReconciliationItem;
use App\Models\User;
use App\Models\WalletFreeze;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Freezes a wallet that holds more than its VFD account, so the customer
 * cannot spend money that is not really there. While frozen, every
 * money-moving request is refused (EnsureWalletNotFrozen). Compliance or a
 * super admin lifts it, with a reason, once the difference is explained.
 */
class WalletGuard
{
    public function activeFreeze(User $user): ?WalletFreeze
    {
        return WalletFreeze::where('user_id', $user->id)->whereNull('unfrozen_at')->latest('id')->first();
    }

    /** Null when the wallet was already frozen. */
    public function freeze(User $user, string $reason, ?ReconciliationItem $item = null, ?string $wallet = null, ?string $vfd = null): ?WalletFreeze
    {
        $freeze = DB::transaction(function () use ($user, $reason, $item, $wallet, $vfd) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($locked->wallet_frozen_at !== null) {
                return null;
            }

            $locked->forceFill(['wallet_frozen_at' => now()])->save();

            return WalletFreeze::create([
                'user_id' => $locked->id,
                'source' => WalletFreeze::SOURCE_RECONCILIATION,
                'reconciliation_item_id' => $item?->id,
                'wallet_balance' => $wallet,
                'vfd_balance' => $vfd,
                'reason' => mb_substr($reason, 0, 500),
                'frozen_at' => now(),
            ]);
        });

        if ($freeze) {
            SecurityEvents::record($user, 'wallet_frozen', $reason, null, null, false);

            ActivityLogger::log(
                userId: $user->id,
                action: 'wallet_frozen',
                description: $reason,
                metadata: ['wallet_freeze_id' => $freeze->id, 'reconciliation_item_id' => $item?->id],
            );
        }

        return $freeze;
    }

    public function unfreeze(User $user, Admin $admin, string $reason, ?Request $request = null): WalletFreeze
    {
        $freeze = DB::transaction(function () use ($user, $admin, $reason) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $freeze = WalletFreeze::where('user_id', $locked->id)->whereNull('unfrozen_at')->lockForUpdate()->latest('id')->first();

            if ($locked->wallet_frozen_at === null && !$freeze) {
                throw ValidationException::withMessages(['wallet' => ['This wallet is not frozen.']]);
            }

            $locked->forceFill(['wallet_frozen_at' => null])->save();

            WalletFreeze::where('user_id', $locked->id)->whereNull('unfrozen_at')->update([
                'unfrozen_at' => now(),
                'unfrozen_by_admin_id' => $admin->id,
                'unfreeze_reason' => mb_substr(trim($reason), 0, 1000),
                'updated_at' => now(),
            ]);

            return $freeze?->fresh();
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'wallet_unfrozen',
            description: "Admin {$admin->email} lifted the wallet freeze: " . mb_substr(trim($reason), 0, 300),
            request: $request,
            metadata: ['wallet_freeze_id' => $freeze?->id],
        );

        return $freeze ?? new WalletFreeze(['user_id' => $user->id]);
    }
}
