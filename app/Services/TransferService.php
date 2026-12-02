<?php

namespace App\Services;

use App\Exceptions\VfdNotSentException;
use App\Models\Beneficiary;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\TransferOrder;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\Vfd\VfdClient;
use App\Services\Vfd\VfdMoveService;
use App\Support\WalletLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Outgoing transfers through VFD.
 *
 *   1. WalletLock for the sender.
 *   2. VFD balance pre-check: the sender's VFD account must cover amount + fees.
 *   3. Reserve (row locks): daily limit on amount + fees, wallet debited,
 *      ledger entry, transfer_orders row with the fee breakdown.
 *   4. VFD moves the amount (to another bank, or to another SecureVest customer).
 *   5. Successful: bank transfers sweep the fees to the corporate account;
 *      in-app transfers credit the recipient. Failed: everything back to the
 *      wallet. Pending: finished by the settlement job (SettleTransferOrder).
 *
 * Charges come from TransferSettings (set by finance on the dashboard).
 * The sender's debit is recorded as 'successful' when reserved and reversed
 * with a credit if the bank refuses, so the ledger always matches the wallet.
 * With VFD_ENABLED=false, steps 2 and 4 are skipped and step 5 runs at once.
 *
 * Profit (saved when the transfer succeeds): the SecureVest fee on bank
 * transfers. The VFD charge and stamp duty are passed on, so they are not
 * profit. Transfers between customers are free, so their profit is 0.
 */
class TransferService
{
    public const PURPOSE_FEE = 'transfer_fee';
    public const PURPOSES = ['transfer_to_bank', 'transfer_to_user'];

    private ?int $categoryId = null;
    private bool $categoryLoaded = false;

    public function __construct(
        private VfdMoveService $moves,
        private VfdClient $vfd,
        private TierLimitService $limits,
        private TransactionHashService $hashes,
        private TransferSettings $settings,
    ) {}

    /** Charges for a bank transfer of $amount. */
    public function fees(float $amount): array
    {
        $vfdCharge = round($this->settings->get('vfd_charge'), 2);
        $stampDuty = $amount >= $this->settings->get('stamp_duty_threshold')
            ? round($this->settings->get('stamp_duty'), 2)
            : 0.0;
        $ownFee = round($this->settings->get('securevest_fee'), 2);
        $feeTotal = round($vfdCharge + $stampDuty + $ownFee, 2);

        return [
            'vfd_charge' => $vfdCharge,
            'stamp_duty' => $stampDuty,
            'securevest_fee' => $ownFee,
            'fee_total' => $feeTotal,
            'total' => round($amount + $feeTotal, 2),
        ];
    }

    // ═════════════════════════════════════════════════════════════════════
    // To another bank
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @param array{code: string, name: string} $bank
     * @throws ValidationException
     * @throws \App\Exceptions\WalletBusyException
     */
    public function sendToBank(User $user, array $bank, string $accountNumber, string $accountName, float $amount, ?string $narration = null, ?Request $request = null): TransferOrder
    {
        $amount = round($amount, 2);
        $fees = $this->fees($amount);
        $narration = trim((string) $narration) ?: "Transfer to {$accountName}";

        return WalletLock::run($user->id, function () use ($user, $bank, $accountNumber, $accountName, $amount, $fees, $narration, $request) {
            if (config('vfd.enabled')) {
                $this->precheck($user, $fees['total']);
            }

            $order = DB::transaction(function () use ($user, $bank, $accountNumber, $accountName, $amount, $fees, $narration, $request) {
                $sender = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $this->limits->assertWithinLimit($sender, $fees['total']);
                $this->assertBalance($sender, $fees['total']);

                $beneficiary = Beneficiary::updateOrCreate(
                    ['user_id' => $sender->id, 'account_number' => $accountNumber, 'bank_code' => $bank['code']],
                    ['account_name' => $accountName, 'bank_name' => $bank['name'], 'last_used_at' => now()],
                );

                $reference = 'TRF-' . Str::upper(Str::random(16));

                $txn = $this->debit($sender, $amount, $fees['fee_total'], $fees['total'], $narration, $reference, $request, [
                    'beneficiary_id' => $beneficiary->id,
                ]);

                return TransferOrder::create([
                    'user_id' => $sender->id,
                    'kind' => 'bank',
                    'reference' => $reference,
                    'transaction_id' => $txn->id,
                    'bank_code' => $bank['code'],
                    'bank_name' => $bank['name'],
                    'account_number' => $accountNumber,
                    'account_name' => $accountName,
                    'amount' => $amount,
                    'vfd_charge' => $fees['vfd_charge'],
                    'stamp_duty' => $fees['stamp_duty'],
                    'securevest_fee' => $fees['securevest_fee'],
                    'fee_total' => $fees['fee_total'],
                    'total' => $fees['total'],
                    'status' => TransferOrder::PENDING,
                    'fee_status' => TransferOrder::FEE_NOT_NEEDED,
                    'narration' => mb_substr($narration, 0, 255),
                ]);
            });

            if (!config('vfd.enabled')) {
                $this->complete($order);

                return $order->fresh();
            }

            try {
                $transfer = $this->moves->sendToBank($user->fresh(), $bank['code'], $accountNumber, $accountName, (string) $amount, $order->reference, $narration, 0);
            } catch (VfdNotSentException|\InvalidArgumentException $e) {
                $this->fail($order, 'Not sent to the bank: ' . $e->getMessage());

                return $order->fresh();
            }

            $this->settle($order, $transfer);

            // We hold the wallet lock, so the fees can be swept right away.
            $this->sweepFee($order->fresh());

            return $order->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // To another SecureVest customer (free)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @throws ValidationException
     * @throws \App\Exceptions\WalletBusyException
     */
    public function sendToUser(User $sender, User $recipient, float $amount, ?string $narration = null, ?Request $request = null): TransferOrder
    {
        $amount = round($amount, 2);
        $narration = trim((string) $narration) ?: "Transfer to @{$recipient->username}";

        return WalletLock::run($sender->id, function () use ($sender, $recipient, $amount, $narration, $request) {
            if (config('vfd.enabled')) {
                if (empty($recipient->vfd_account_number)) {
                    throw ValidationException::withMessages(['username' => ['This user cannot receive money yet.']]);
                }

                $this->precheck($sender, $amount);
            }

            $order = DB::transaction(function () use ($sender, $recipient, $amount, $narration, $request) {
                // Both rows, in id order, so two people sending to each other can't deadlock.
                $locked = User::whereIn('id', [$sender->id, $recipient->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $from = $locked->get($sender->id);
                $to = $locked->get($recipient->id);

                if (!$from || !$to) {
                    throw ValidationException::withMessages(['username' => ['This transfer could not be completed.']]);
                }

                $this->limits->assertWithinLimit($from, $amount);
                $this->assertBalance($from, $amount);

                // The recipient's maximum covers their wallet AND savings.
                $this->limits->assertCanHold($to, $amount, 'The recipient cannot receive this amount at their current account level.');

                $reference = 'TRF-' . Str::upper(Str::random(16));

                $txn = $this->debit($from, $amount, 0, $amount, $narration, $reference, $request, [
                    'recipient_user_id' => $to->id,
                ]);

                return TransferOrder::create([
                    'user_id' => $from->id,
                    'kind' => 'user',
                    'reference' => $reference,
                    'transaction_id' => $txn->id,
                    'recipient_user_id' => $to->id,
                    'amount' => $amount,
                    'fee_total' => 0,
                    'total' => $amount,
                    'status' => TransferOrder::PENDING,
                    'fee_status' => TransferOrder::FEE_NOT_NEEDED,
                    'narration' => mb_substr($narration, 0, 255),
                ]);
            });

            if (!config('vfd.enabled')) {
                $this->complete($order);

                return $order->fresh();
            }

            try {
                $transfer = $this->moves->sendToUser($sender->fresh(), $recipient->fresh(), (string) $amount, $order->reference, $narration);
            } catch (VfdNotSentException|\InvalidArgumentException $e) {
                $this->fail($order, 'Not sent to the bank: ' . $e->getMessage());

                return $order->fresh();
            }

            $this->settle($order, $transfer);

            return $order->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Settlement (request, or the SettleTransferOrder listener)
    // ═════════════════════════════════════════════════════════════════════

    public function settle(TransferOrder $order, VfdTransfer $transfer): void
    {
        if ($transfer->isSuccessful()) {
            $this->complete($order);
        } elseif ($transfer->isFailed()) {
            $this->fail($order, $transfer->failure_reason ?: 'The bank did not complete the transfer.');
        }
        // Pending: the settlement job finishes it.
    }

    /** The money arrived. In-app: credit the recipient. Bank: fees now due. */
    public function complete(TransferOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $recipient = $order->recipient_user_id
                ? User::whereKey($order->recipient_user_id)->lockForUpdate()->first()
                : null;
            $o = TransferOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($o->status !== TransferOrder::PENDING) {
                return;
            }

            $update = [
                'status' => TransferOrder::SUCCESSFUL,
                'completed_at' => now(),
                'profit' => self::profitFor($o),
                'fee_status' => ($o->kind === 'bank' && config('vfd.enabled') && (float) $o->fee_total > 0)
                    ? TransferOrder::FEE_PENDING
                    : TransferOrder::FEE_NOT_NEEDED,
            ];

            if ($o->kind === 'user' && $recipient) {
                $sender = User::find($o->user_id);
                $before = round((float) $recipient->ngn_balance, 2);
                $after = round($before + (float) $o->amount, 2);
                $recipient->forceFill(['ngn_balance' => $after])->save();

                $credit = Transaction::create([
                    'reference' => $o->reference . '-C',
                    'user_id' => $recipient->id,
                    'transaction_category_id' => $this->categoryId(),
                    'sender_user_id' => $o->user_id,
                    'type' => 'credit',
                    'channel' => 'app',
                    'currency' => 'NGN',
                    'amount' => $o->amount,
                    'fee' => 0,
                    'total_amount' => $o->amount,
                    'ngn_balance_before' => $before,
                    'ngn_balance_after' => $after,
                    'usd_balance_before' => $recipient->usd_balance,
                    'usd_balance_after' => $recipient->usd_balance,
                    'status' => 'successful',
                    'initiated_at' => now(),
                    'completed_at' => now(),
                    'provider' => 'vfd',
                    'provider_reference' => $o->reference,
                    'narration' => 'Received from @' . ($sender?->username ?? 'a SecureVest user'),
                ]);

                $this->hashes->chainAndSave($credit);
                $update['recipient_transaction_id'] = $credit->id;

                ActivityLogger::log(
                    userId: $recipient->id,
                    action: 'user_transfer_received',
                    description: "Received ₦{$o->amount} from @" . ($sender?->username ?? 'unknown'),
                    metadata: ['transfer_order_id' => $o->id],
                );
            }

            $o->forceFill($update)->save();

            ActivityLogger::log(
                userId: $o->user_id,
                action: $o->kind === 'bank' ? 'transfer_successful' : 'user_transfer_sent',
                description: $o->kind === 'bank'
                    ? "Transferred ₦{$o->amount} to {$o->account_name} ({$o->bank_name}), charges ₦{$o->fee_total}"
                    : "Sent ₦{$o->amount} to user #{$o->recipient_user_id}",
                metadata: ['transfer_order_id' => $o->id, 'reference' => $o->reference],
            );
        });
    }

    /** The bank refused: everything, fees included, back to the sender. */
    public function fail(TransferOrder $order, string $reason): void
    {
        DB::transaction(function () use ($order, $reason) {
            $sender = User::whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            $o = TransferOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($o->status !== TransferOrder::PENDING) {
                return;
            }

            $before = round((float) $sender->ngn_balance, 2);
            $after = round($before + (float) $o->total, 2);
            $sender->forceFill(['ngn_balance' => $after])->save();

            $refund = Transaction::create([
                'reference' => $o->reference . '-R',
                'user_id' => $sender->id,
                'transaction_category_id' => $this->categoryId(),
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $o->total,
                'fee' => 0,
                'total_amount' => $o->total,
                'ngn_balance_before' => $before,
                'ngn_balance_after' => $after,
                'usd_balance_before' => $sender->usd_balance,
                'usd_balance_after' => $sender->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'vfd',
                'provider_reference' => $o->reference,
                'narration' => Str::limit("Reversed: {$o->narration}", 250, ''),
            ]);

            $this->hashes->chainAndSave($refund);

            $o->forceFill([
                'status' => TransferOrder::FAILED,
                'failure_reason' => mb_substr($reason, 0, 1000),
                'reversal_transaction_id' => $refund->id,
                'completed_at' => now(),
            ])->save();

            ActivityLogger::log(
                userId: $sender->id,
                action: 'transfer_failed',
                description: "Transfer of ₦{$o->amount} failed; ₦{$o->total} returned to wallet",
                metadata: ['transfer_order_id' => $o->id, 'reason' => $reason],
            );
        });
    }

    /** What SecureVest earns on a successful transfer. */
    public static function profitFor(TransferOrder $order): string
    {
        return $order->kind === 'bank' ? number_format((float) $order->securevest_fee, 2, '.', '') : '0.00';
    }

    // ═════════════════════════════════════════════════════════════════════
    // Fees: customer's VFD account -> corporate account
    // ═════════════════════════════════════════════════════════════════════

    /** The caller must hold WalletLock for the order's customer. */
    public function sweepFee(TransferOrder $order): void
    {
        if ($order->fee_status !== TransferOrder::FEE_PENDING || !config('vfd.enabled')) {
            return;
        }

        if (!$order->fee_reference) {
            $order->forceFill(['fee_reference' => 'TFEE-' . Str::upper(Str::random(16))])->save();
        }

        try {
            $transfer = $this->moves->debitToPool(
                User::findOrFail($order->user_id),
                (string) $order->fee_total,
                $order->fee_reference,
                self::PURPOSE_FEE,
                'SecureVest transfer charges ' . $order->reference,
            );
        } catch (VfdNotSentException|\InvalidArgumentException $e) {
            $order->forceFill(['fee_attempts' => $order->fee_attempts + 1])->save();
            Log::warning('Transfer fee sweep not sent', ['order_id' => $order->id, 'error' => $e->getMessage()]);

            return;
        }

        $this->settleFee($order, $transfer);
    }

    public function settleFee(TransferOrder $order, VfdTransfer $transfer): void
    {
        DB::transaction(function () use ($order, $transfer) {
            $o = TransferOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($o->fee_status !== TransferOrder::FEE_PENDING || $o->fee_reference !== $transfer->reference) {
                return;
            }

            if ($transfer->isSuccessful()) {
                $o->forceFill(['fee_status' => TransferOrder::FEE_SWEPT])->save();
            } elseif ($transfer->isFailed()) {
                // A failed reference can't be reused: the next attempt gets a new one.
                $o->forceFill(['fee_reference' => null, 'fee_attempts' => $o->fee_attempts + 1])->save();

                Log::warning('Transfer fee sweep failed; will retry', ['order_id' => $o->id, 'reason' => $transfer->failure_reason]);
            }
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    private function precheck(User $user, float $total): void
    {
        if (empty($user->vfd_account_number)) {
            throw ValidationException::withMessages(['amount' => ['Your account is not ready yet. Please complete identity verification first.']]);
        }

        $enquiry = $this->vfd->accountEnquiry((string) $user->vfd_account_number);

        if (!($enquiry['success'] ?? false)) {
            throw ValidationException::withMessages(['amount' => ["We couldn't reach the bank to confirm your balance. Please try again in a moment."]]);
        }

        if ((float) $enquiry['account_balance'] + 0.005 < $total) {
            Log::warning('Transfer pre-check: VFD balance below amount + fees', [
                'user_id' => $user->id,
                'needed' => $total,
                'vfd_balance' => $enquiry['account_balance'],
                'wallet_balance' => $user->ngn_balance,
            ]);

            throw ValidationException::withMessages(['amount' => ['Insufficient balance in your account.']]);
        }
    }

    private function assertBalance(User $locked, float $total): void
    {
        if (round((float) $locked->ngn_balance, 2) + 0.005 < $total) {
            throw ValidationException::withMessages(['amount' => ['Insufficient balance.']]);
        }
    }

    private function debit(User $locked, float $amount, float $fee, float $total, string $narration, string $reference, ?Request $request, array $extra): Transaction
    {
        $before = round((float) $locked->ngn_balance, 2);
        $after = round($before - $total, 2);
        $locked->forceFill(['ngn_balance' => $after])->save();

        $txn = Transaction::create($extra + [
            'reference' => $reference . '-D',
            'user_id' => $locked->id,
            'transaction_category_id' => $this->categoryId(),
            'type' => 'debit',
            'channel' => 'app',
            'currency' => 'NGN',
            'amount' => $amount,
            'fee' => $fee,
            'total_amount' => $total,
            'ngn_balance_before' => $before,
            'ngn_balance_after' => $after,
            'usd_balance_before' => $locked->usd_balance,
            'usd_balance_after' => $locked->usd_balance,
            'status' => 'successful',
            'initiated_at' => now(),
            'completed_at' => now(),
            'provider' => 'vfd',
            'provider_reference' => $reference,
            'narration' => mb_substr($narration, 0, 255),
            'ip_address' => $request?->ip(),
        ]);

        $this->hashes->chainAndSave($txn);

        return $txn;
    }

    private function categoryId(): ?int
    {
        if (!$this->categoryLoaded) {
            $this->categoryId = TransactionCategory::where('slug', 'transfer')->value('id');
            $this->categoryLoaded = true;
        }

        return $this->categoryId;
    }
}
