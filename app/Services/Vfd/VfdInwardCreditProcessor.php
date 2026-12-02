<?php

namespace App\Services\Vfd;

use App\Exceptions\WalletBusyException;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\VfdInwardCredit;
use App\Models\VfdTransfer;
use App\Services\ActivityLogger;
use App\Services\TierLimitService;
use App\Services\TransactionHashService;
use App\Support\WalletLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turns a stored VFD inward-credit notification into a wallet credit, once.
 *
 *   1. Ignore SecureVest's own movements (corporate account, our own transfers).
 *   2. Find the customer by VFD account number.
 *   3. Under the customer's wallet lock, ask VFD for the live balance.
 *   4. Credit only if VFD's balance covers the wallet after this credit;
 *      otherwise hold and retry later.
 *   5. The money has already arrived, so it is always credited. If it takes
 *      the customer over their tier's maximum (wallet + savings), compliance
 *      gets an AML alert to review.
 */
class VfdInwardCreditProcessor
{
    private ?int $categoryId = null;
    private bool $categoryLoaded = false;

    public function __construct(
        private VfdClient $vfd,
        private TransactionHashService $hashes,
        private TierLimitService $limits,
    ) {}

    /** Returns the credit's status afterwards. Never throws for expected outcomes. */
    public function process(VfdInwardCredit $credit): string
    {
        if (!in_array($credit->status, [VfdInwardCredit::RECEIVED, VfdInwardCredit::HELD], true)) {
            return $credit->status;
        }

        if ($reason = $this->ownMovement($credit)) {
            return $this->finish($credit, VfdInwardCredit::IGNORED, $reason);
        }

        $amount = round((float) $credit->amount, 2);

        if ($amount <= 0) {
            return $this->finish($credit, VfdInwardCredit::REJECTED, 'Amount is zero or not a number.');
        }

        $user = User::where('vfd_account_number', $credit->account_number)->first();

        if (!$user) {
            return $this->hold($credit, 'No SecureVest customer has this VFD account number.');
        }

        try {
            return WalletLock::run($user->id, fn () => $this->creditUnderLock($credit, $user->id, $amount));
        } catch (WalletBusyException $e) {
            return $this->hold($credit, 'The customer wallet was busy. Will retry.', $user->id);
        }
    }

    private function creditUnderLock(VfdInwardCredit $credit, int $userId, float $amount): string
    {
        // The VFD call happens under the wallet lock but outside any DB transaction.
        $enquiry = $this->vfd->accountEnquiry($credit->account_number);

        if (!($enquiry['success'] ?? false)) {
            return $this->hold($credit, 'Could not confirm with VFD: ' . ($enquiry['message'] ?? 'no answer') . '. Will retry.', $userId);
        }

        $live = round((float) $enquiry['account_balance'], 2);

        $status = DB::transaction(function () use ($credit, $userId, $amount, $live) {
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $locked = VfdInwardCredit::whereKey($credit->id)->lockForUpdate()->firstOrFail();

            // Re-check after locking: another run may have credited it already.
            if (!in_array($locked->status, [VfdInwardCredit::RECEIVED, VfdInwardCredit::HELD], true)) {
                return $locked->status;
            }

            $before = round((float) $user->ngn_balance, 2);
            $after = round($before + $amount, 2);

            // The wallet mirrors the customer's VFD account, so VFD must hold at
            // least the wallet balance after this credit. If not, the money hasn't
            // landed (or is already accounted for): don't credit.
            if ($live + 0.005 < $after) {
                $locked->forceFill([
                    'status' => VfdInwardCredit::HELD,
                    'user_id' => $user->id,
                    'live_balance' => $live,
                    'reason' => "VFD balance (₦{$live}) does not cover the wallet after this credit (₦{$after}). Will retry.",
                    'attempts' => $locked->attempts + 1,
                    'last_attempt_at' => now(),
                ])->save();

                return VfdInwardCredit::HELD;
            }

            $user->forceFill(['ngn_balance' => $after])->save();

            $sender = trim((string) $locked->originator_account_name) ?: 'bank transfer';

            $transaction = Transaction::create([
                'reference' => 'DEP-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $this->categoryId(),
                'type' => 'credit',
                'channel' => 'api', // allowed: app, ussd, web, api. VFD notifies server to server.
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $before,
                'ngn_balance_after' => $after,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'vfd',
                'narration' => Str::limit("Deposit from {$sender}", 250, ''),
                'ip_address' => null,
            ]);

            $this->hashes->chainAndSave($transaction);

            $locked->forceFill([
                'status' => VfdInwardCredit::CREDITED,
                'user_id' => $user->id,
                'transaction_id' => $transaction->id,
                'live_balance' => $live,
                'reason' => null,
                'attempts' => $locked->attempts + 1,
                'last_attempt_at' => now(),
                'credited_at' => now(),
            ])->save();

            ActivityLogger::log(
                userId: $user->id,
                action: 'wallet_deposit',
                description: "₦{$amount} deposited by bank transfer",
                metadata: ['vfd_inward_credit_id' => $locked->id, 'transaction_id' => $transaction->id],
            );

            return VfdInwardCredit::CREDITED;
        });

        // After the commit: the credit stands whatever happens here.
        if ($status === VfdInwardCredit::CREDITED) {
            $this->limits->flagIfOverMaxBalance(
                User::findOrFail($userId),
                'a ₦' . number_format($amount, 2) . ' bank deposit',
                ['vfd_inward_credit_id' => $credit->id, 'amount' => $amount],
            );
        }

        return $status;
    }

    /** Returns a reason if this credit is SecureVest's own money movement. */
    private function ownMovement(VfdInwardCredit $credit): ?string
    {
        $corporate = (string) config('vfd.corporate_account');

        if ($corporate !== '' && $credit->originator_account_number === $corporate) {
            return 'Sent from the SecureVest corporate account: a SecureVest movement, recorded by the transfer itself.';
        }

        if ($corporate !== '' && $credit->account_number === $corporate) {
            return 'Credit into the SecureVest corporate account, not a customer account. Reconcile separately.';
        }

        $matches = VfdTransfer::query()
            ->where(function ($q) use ($credit) {
                $q->where('reference', $credit->reference)->orWhere('vfd_reference', $credit->reference);

                if ($credit->session_id) {
                    $q->orWhere('session_id', $credit->session_id);
                }
            })
            ->exists();

        return $matches ? 'Matches a SecureVest VFD transfer: recorded by the transfer itself.' : null;
    }

    private function hold(VfdInwardCredit $credit, string $reason, ?int $userId = null): string
    {
        $credit->forceFill([
            'status' => VfdInwardCredit::HELD,
            'user_id' => $userId ?? $credit->user_id,
            'reason' => $reason,
            'attempts' => $credit->attempts + 1,
            'last_attempt_at' => now(),
        ])->save();

        Log::info('VFD inward credit held', ['id' => $credit->id, 'reason' => $reason]);

        return VfdInwardCredit::HELD;
    }

    private function finish(VfdInwardCredit $credit, string $status, string $reason): string
    {
        $credit->forceFill([
            'status' => $status,
            'reason' => $reason,
            'attempts' => $credit->attempts + 1,
            'last_attempt_at' => now(),
        ])->save();

        Log::info('VFD inward credit ' . $status, ['id' => $credit->id, 'reason' => $reason]);

        return $status;
    }

    private function categoryId(): ?int
    {
        if (!$this->categoryLoaded) {
            $this->categoryId = TransactionCategory::where('slug', config('vfd.deposit_category_slug'))->value('id');
            $this->categoryLoaded = true;
        }

        return $this->categoryId;
    }
}
