<?php

namespace App\Services;

use App\Models\AccountStatusLog;
use App\Models\BillPayment;
use App\Models\CardOperation;
use App\Models\CurrencyConversion;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\TransferOrder;
use App\Models\User;
use App\Models\VirtualCard;
use App\Models\WalletFreeze;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * A customer closing their own account.
 *
 * Closing sets the account to "deactivated" and signs out every device.
 * Nothing is deleted: transaction, KYC and AML records are kept as the law
 * requires, and support can reopen the account.
 *
 * Refused while there is money anywhere on the account or anything is still
 * in progress with the bank.
 */
class AccountClosure
{
    public const REASONS = [
        'not_using' => 'I no longer use it',
        'another_app' => 'I use another app',
        'fees' => 'Fees or limits',
        'problem' => 'I had a problem',
        'privacy' => 'Privacy',
        'other' => 'Something else',
    ];

    /**
     * What stops this account being closed. Empty = it can be closed.
     *
     * @return array<int, array{key: string, message: string}>
     */
    public function blockers(User $user): array
    {
        $b = [];

        if ((float) $user->ngn_balance > 0) {
            $b[] = ['key' => 'ngn_balance', 'message' => 'Move your Naira balance to a bank account.'];
        }

        if ((float) $user->usd_balance > 0) {
            $b[] = ['key' => 'usd_balance', 'message' => 'Convert or move your dollar balance.'];
        }

        if (SavingsPlan::where('user_id', $user->id)->whereIn('status', ['active', 'matured'])->exists()) {
            $b[] = ['key' => 'savings', 'message' => 'Withdraw or end your savings plans.'];
        }

        if (VirtualCard::where('user_id', $user->id)->where('status', '!=', VirtualCard::TERMINATED)->exists()) {
            $b[] = ['key' => 'cards', 'message' => 'Withdraw from and delete your dollar cards.'];
        }

        if ($this->inProgress($user)) {
            $b[] = ['key' => 'in_progress', 'message' => 'Wait for your pending transactions to finish.'];
        }

        if (WalletFreeze::where('user_id', $user->id)->whereNull('unfrozen_at')->exists()) {
            $b[] = ['key' => 'hold', 'message' => 'Your account has a hold on it. Please contact support.'];
        }

        return $b;
    }

    public function close(User $user, string $reason, ?string $note, Request $request): void
    {
        DB::transaction(function () use ($user, $reason, $note) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            // Checked again under the lock, so money can't arrive in between.
            if ($blockers = $this->blockers($locked)) {
                throw ValidationException::withMessages(['account' => [$blockers[0]['message']]]);
            }

            $locked->forceFill(['status' => 'deactivated'])->save();

            AccountStatusLog::create([
                'user_id' => $locked->id,
                'status' => 'deactivated',
                'reason' => 'Closed by the customer: ' . (self::REASONS[$reason] ?? $reason),
                'notes' => $note,
                'changed_by' => null,
                'is_system_generated' => false,
                'effective_at' => now(),
            ]);

            // Every device is signed out.
            $locked->tokens()->delete();
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'account_closed',
            description: 'Customer closed their account: ' . (self::REASONS[$reason] ?? $reason),
            request: $request,
            metadata: ['reason' => $reason, 'note' => $note],
        );

        SecurityEvents::record($user, 'account_closed', 'The customer closed their account in the app.', $request, oncePerWindow: false);

        try {
            Mail::raw(
                "Hello,\n\nYour SecureVest account was closed on "
                . now()->timezone('Africa/Lagos')->format('j M Y, g:i a')
                . ".\n\nIf you did not do this, or you want to reopen it, contact SecureVest support.\n\nSecureVest",
                fn ($m) => $m->to($user->email)->subject('Your SecureVest account is closed'),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function inProgress(User $user): bool
    {
        return SavingsMovement::where('user_id', $user->id)->where('status', SavingsMovement::RESERVED)->exists()
            || TransferOrder::where('user_id', $user->id)->where('status', TransferOrder::PENDING)->exists()
            || TransferOrder::where('user_id', $user->id)->where('fee_status', TransferOrder::FEE_PENDING)->exists()
            || CurrencyConversion::where('user_id', $user->id)->where('status', CurrencyConversion::RESERVED)->exists()
            || BillPayment::where('user_id', $user->id)
                ->whereIn('status', [BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::REFUND_PENDING])->exists()
            || CardOperation::where('user_id', $user->id)
                ->whereIn('status', [CardOperation::CHARGING, CardOperation::RESERVED, CardOperation::REFUND_PENDING])->exists();
    }
}
