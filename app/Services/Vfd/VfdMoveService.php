<?php

namespace App\Services\Vfd;

use App\Events\VfdTransferSettled;
use App\Exceptions\VfdNotSentException;
use App\Models\User;
use App\Models\VfdTransfer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves REAL naira at VFD. Every move starts from an account SecureVest
 * controls: the customer's own VFD account, or the SecureVest corporate account.
 *
 *   debitToPool()     customer VFD account -> corporate account   (saving)
 *   creditFromPool()  corporate account -> customer VFD account   (withdrawal, maturity, refund)
 *   sendToUser()      customer VFD account -> another SecureVest customer
 *   sendToBank()      customer VFD account -> any other bank
 *   recheck()         ask VFD what happened to a pending move
 *
 * It does NOT touch wallet balances in our database: the caller does that.
 *
 * Rules:
 *   - Every move is recorded in vfd_transfers BEFORE the VFD call.
 *   - Same reference twice = same move; it is never sent a second time.
 *   - 'failed' ONLY when VFD explicitly says so. Timeouts and unknown codes stay 'pending'.
 *   - The caller must hold WalletLock for the customer while calling this.
 *   - Invalid input -> \InvalidArgumentException (nothing recorded, nothing sent).
 *   - Integration switched off or a failure before sending -> VfdNotSentException.
 */
class VfdMoveService
{
    public function __construct(private VfdClient $vfd)
    {
    }

    // ─────────────────────────────────────────────────────────────────────
    // Public moves
    // ─────────────────────────────────────────────────────────────────────
    public function debitToPool(User $user, string|float $amount, string $reference, string $purpose, string $narration): VfdTransfer
    {
        return $this->run($user, VfdTransfer::DEBIT_TO_POOL, $amount, $reference, $purpose, $narration, function () use ($user) {
            $account = $this->ownAccount($user);

            return ['kind' => VfdTransfer::INTRA, 'from' => $account, 'to' => $this->pool($account)];
        });
    }

    public function creditFromPool(User $user, string|float $amount, string $reference, string $purpose, string $narration): VfdTransfer
    {
        return $this->run($user, VfdTransfer::CREDIT_FROM_POOL, $amount, $reference, $purpose, $narration, function () use ($user) {
            // Money owed to a suspended customer can still be returned to their own account.
            $account = $this->ownAccount($user, allowInactive: true);

            return ['kind' => VfdTransfer::INTRA, 'from' => $this->pool($account), 'to' => $account];
        });
    }

    public function sendToUser(User $sender, User $recipient, string|float $amount, string $reference, string $narration): VfdTransfer
    {
        return $this->run($sender, VfdTransfer::USER_TO_USER, $amount, $reference, 'transfer_to_user', $narration, function () use ($sender, $recipient) {
            if ((int) $sender->id === (int) $recipient->id) {
                throw new \DomainException('Cannot send to yourself.');
            }

            $from = $this->ownAccount($sender);

            // Test money must never reach a real customer.
            if ($sender->inTestMode() && !$recipient->is_tester) {
                throw new \DomainException('Test accounts can only send to other test accounts.');
            }

            if (empty($recipient->vfd_account_number)) {
                throw new \DomainException('Recipient has no VFD account.');
            }

            if ($recipient->status !== 'active') {
                throw new \DomainException('Recipient account is not active.');
            }

            return [
                'kind' => VfdTransfer::INTRA,
                'from' => $from,
                'to' => $recipient->vfd_account_number,
                'to_name' => trim(($recipient->first_name ?? '') . ' ' . ($recipient->last_name ?? '')),
            ];
        });
    }

    /**
     * @param string|float $charge What VFD itself will take from the sender's account
     *                             on top of $amount (its fee + stamp duty). Used only
     *                             for the balance pre-check.
     */
    public function sendToBank(User $sender, string $bankCode, string $accountNumber, string $accountName, string|float $amount, string $reference, string $narration, string|float $charge = 0): VfdTransfer
    {
        return $this->run($sender, VfdTransfer::USER_TO_BANK, $amount, $reference, 'transfer_to_bank', $narration, function () use ($sender, $bankCode, $accountNumber, $accountName, $charge) {
            if (!preg_match('/^\d{10}$/', $accountNumber)) {
                throw new \DomainException('Invalid destination account number.');
            }

            if ($bankCode === '' || trim($accountName) === '') {
                throw new \DomainException('Recipient bank or name missing.');
            }

            return [
                'kind' => VfdTransfer::INTER,
                'from' => $this->ownAccount($sender),
                'to' => $accountNumber,
                'to_bank' => $bankCode,
                'to_name' => trim($accountName),
                'charge' => $this->money($charge),
            ];
        });
    }

    /**
     * Ask VFD what happened to a pending move. Only changes the status on a
     * definite answer.
     */
    public function recheck(VfdTransfer $transfer): VfdTransfer
    {
        if (!$transfer->isPending()) {
            return $transfer;
        }

        $tsq = $this->vfd->transactionStatus($transfer->reference);

        $this->applyOutcome($transfer, $tsq['outcome'], [
            'vfd_code' => $tsq['code'],
            'failure_reason' => $tsq['outcome'] === 'failed' ? ($tsq['message'] ?? 'Failed (status query)') : null,
        ], countCheck: true);

        return $transfer->refresh();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Core
    // ─────────────────────────────────────────────────────────────────────
    private function run(User $owner, string $direction, string|float $amount, string $reference, string $purpose, string $narration, callable $resolvePlan): VfdTransfer
    {
        // Test accounts (testers, while VFD is off) never reach VFD: the move
        // is recorded as successful and nothing is sent.
        if ($owner->inTestMode()) {
            return $this->simulate($owner, $direction, $amount, $reference, $purpose, $narration, $resolvePlan);
        }

        if (!config('vfd.enabled')) {
            throw new VfdNotSentException('VFD integration is switched off (VFD_ENABLED=false).');
        }

        try {
            $prepared = $this->prepare($owner, $direction, $amount, $reference, $purpose, $narration, $resolvePlan);
        } catch (\InvalidArgumentException|VfdNotSentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('VfdMove: failed before sending', ['reference' => $reference, 'error' => $e->getMessage()]);

            throw new VfdNotSentException('Transfer was not sent: ' . $e->getMessage(), 0, $e);
        }

        // Rejected or replayed: nothing to send.
        if ($prepared instanceof VfdTransfer) {
            return $prepared;
        }

        ['transfer' => $transfer, 'from' => $from, 'to' => $to, 'plan' => $plan, 'amount' => $amount] = $prepared;

        // ── The VFD call ──────────────────────────────────────────────────
        $result = $plan['kind'] === VfdTransfer::INTRA
            ? $this->vfd->intraTransfer($from, $to, $amount, $reference, $narration)
            : $this->vfd->interTransfer($from, $plan['to'], $plan['to_bank'], $plan['to_name'], $amount, $reference, $narration);

        $this->applyOutcome($transfer, $result['outcome'], [
            'vfd_code' => $result['code'],
            'vfd_reference' => $result['vfd_reference'],
            'session_id' => $result['session_id'],
            'response' => is_array($result['raw']) ? $result['raw'] : ['body' => (string) $result['raw']],
            'failure_reason' => $result['outcome'] === 'failed' ? ($result['message'] ?? $result['description']) : null,
        ]);

        $transfer->refresh();

        // VFD often confirms within seconds: one quick re-check before handing back.
        if ($transfer->isPending()) {
            sleep(3);
            $transfer = $this->recheck($transfer);
        }

        Log::info('VfdMove: finished', [
            'reference' => $reference,
            'user_id' => $owner->id,
            'direction' => $direction,
            'amount' => $amount,
            'status' => $transfer->status,
        ]);

        return $transfer;
    }

    /**
     * Test mode: the same checks and the same record in vfd_transfers, but
     * nothing is sent to VFD and the move is marked successful.
     */
    private function simulate(User $owner, string $direction, string|float $amount, string $reference, string $purpose, string $narration, callable $resolvePlan): VfdTransfer
    {
        $amount = $this->money($amount);

        if (!preg_match('/^[A-Za-z0-9\-_]{6,60}$/', $reference)) {
            throw new \InvalidArgumentException('Invalid transfer reference.');
        }

        if (!preg_match('/^[a-z0-9_]{2,50}$/', $purpose)) {
            throw new \InvalidArgumentException('Invalid transfer purpose.');
        }

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw new \InvalidArgumentException('Amount must be greater than zero.');
        }

        if (bccomp($amount, $this->money(config('vfd.max_move', 1000000)), 2) === 1) {
            throw new \InvalidArgumentException('Amount exceeds the per-transfer limit.');
        }

        $existing = VfdTransfer::where('reference', $reference)->first();

        if ($existing) {
            return $this->replay($existing, $owner, $direction, $amount);
        }

        $base = [
            'user_id' => $owner->id,
            'reference' => $reference,
            'direction' => $direction,
            'purpose' => $purpose,
            'amount' => $amount,
            'narration' => mb_substr($narration, 0, 255),
        ];

        try {
            $plan = $resolvePlan();
        } catch (\DomainException $e) {
            return $this->rejected($base + ['transfer_kind' => VfdTransfer::INTRA, 'from_account' => '', 'to_account' => ''], $e->getMessage());
        }

        $base += [
            'transfer_kind' => $plan['kind'],
            'from_account' => $plan['from'],
            'to_account' => $plan['to'],
            'to_bank_code' => $plan['to_bank'] ?? null,
            'to_name' => $plan['to_name'] ?? null,
        ];

        try {
            $transfer = VfdTransfer::create($base + [
                'status' => VfdTransfer::SUCCESSFUL,
                'completed_at' => now(),
                'vfd_code' => '00',
                'vfd_reference' => 'TEST-' . strtoupper(\Illuminate\Support\Str::random(12)),
                'response' => ['test' => true],
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return $this->replay(VfdTransfer::where('reference', $reference)->firstOrFail(), $owner, $direction, $amount);
        }

        try {
            VfdTransferSettled::dispatch($transfer->fresh());
        } catch (\Throwable $e) {
            report($e);
        }

        Log::info('VfdMove: TEST MODE move recorded, nothing sent', ['reference' => $reference, 'user_id' => $owner->id, 'direction' => $direction, 'amount' => $amount]);

        return $transfer->refresh();
    }

    /**
     * Everything before the VFD call. Returns a VfdTransfer when there is
     * nothing to send (rejected or replayed), otherwise the pending record
     * plus the enquiry data needed for the call.
     */
    private function prepare(User $owner, string $direction, string|float $amount, string $reference, string $purpose, string $narration, callable $resolvePlan): VfdTransfer|array
    {
        $amount = $this->money($amount);

        if (!preg_match('/^[A-Za-z0-9\-_]{6,60}$/', $reference)) {
            throw new \InvalidArgumentException('Invalid transfer reference.');
        }

        if (!preg_match('/^[a-z0-9_]{2,50}$/', $purpose)) {
            throw new \InvalidArgumentException('Invalid transfer purpose.');
        }

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw new \InvalidArgumentException('Amount must be greater than zero.');
        }

        $maxMove = $this->money(config('vfd.max_move', 1000000));

        if (bccomp($amount, $maxMove, 2) === 1) {
            throw new \InvalidArgumentException('Amount exceeds the per-transfer limit of ₦' . number_format((float) $maxMove, 2) . '.');
        }

        // ── Same reference = same move ────────────────────────────────────
        $existing = VfdTransfer::where('reference', $reference)->first();

        if ($existing) {
            return $this->replay($existing, $owner, $direction, $amount);
        }

        $base = [
            'user_id' => $owner->id,
            'reference' => $reference,
            'direction' => $direction,
            'purpose' => $purpose,
            'amount' => $amount,
            'narration' => mb_substr($narration, 0, 255),
        ];

        // ── Resolve accounts (only ones we are allowed to touch) ──────────
        try {
            $plan = $resolvePlan();
        } catch (\DomainException $e) {
            return $this->rejected($base + ['transfer_kind' => VfdTransfer::INTRA, 'from_account' => '', 'to_account' => ''], $e->getMessage());
        }

        $base += [
            'transfer_kind' => $plan['kind'],
            'from_account' => $plan['from'],
            'to_account' => $plan['to'],
            'to_bank_code' => $plan['to_bank'] ?? null,
            'to_name' => $plan['to_name'] ?? null,
        ];

        // ── Live details + balance from VFD ───────────────────────────────
        $from = $this->vfd->accountEnquiry($plan['from']);

        if (!$from['success']) {
            return $this->rejected($base, 'Source enquiry failed: ' . $from['message']);
        }

        $to = null;

        if ($plan['kind'] === VfdTransfer::INTRA) {
            $to = $this->vfd->accountEnquiry($plan['to']);

            if (!$to['success']) {
                return $this->rejected($base, 'Destination enquiry failed: ' . $to['message']);
            }
        }

        $required = bcadd($amount, $plan['charge'] ?? '0.00', 2);

        if (bccomp($from['account_balance'], $required, 2) < 0) {
            if ($direction === VfdTransfer::CREDIT_FROM_POOL) {
                Log::critical('VfdMove: CORPORATE ACCOUNT BALANCE TOO LOW', [
                    'balance' => $from['account_balance'],
                    'required' => $required,
                    'reference' => $reference,
                ]);
            }

            return $this->rejected($base, 'Insufficient balance in source account.');
        }

        // ── Record BEFORE the call ────────────────────────────────────────
        try {
            $transfer = VfdTransfer::create($base + ['status' => VfdTransfer::PENDING]);
        } catch (UniqueConstraintViolationException $e) {
            return $this->replay(VfdTransfer::where('reference', $reference)->firstOrFail(), $owner, $direction, $amount);
        }

        return ['transfer' => $transfer, 'from' => $from, 'to' => $to, 'plan' => $plan, 'amount' => $amount];
    }

    /**
     * Move a PENDING row to its final state exactly once (row-locked).
     * Fires VfdTransferSettled after the change is committed.
     */
    private function applyOutcome(VfdTransfer $transfer, string $outcome, array $fields, bool $countCheck = false): void
    {
        $settled = DB::transaction(function () use ($transfer, $outcome, $fields, $countCheck) {
            $row = VfdTransfer::whereKey($transfer->id)->lockForUpdate()->first();

            if (!$row || !$row->isPending()) {
                return false;
            }

            $update = array_filter($fields, fn ($v) => $v !== null);

            if ($countCheck) {
                $update['check_attempts'] = $row->check_attempts + 1;
                $update['last_checked_at'] = now();
            }

            $final = false;

            if ($outcome === 'successful') {
                $update['status'] = VfdTransfer::SUCCESSFUL;
                $update['completed_at'] = now();
                unset($update['failure_reason']);
                $final = true;
            } elseif ($outcome === 'failed') {
                $update['status'] = VfdTransfer::FAILED;
                $final = true;
            }

            $row->update($update);

            return $final;
        });

        if ($settled) {
            try {
                VfdTransferSettled::dispatch($transfer->fresh());
            } catch (\Throwable $e) {
                // A listener failing must not undo a settled transfer; the
                // settlement job picks up anything left unfinished.
                report($e);
            }
        }
    }

    private function replay(VfdTransfer $existing, User $owner, string $direction, string $amount): VfdTransfer
    {
        if (
            (int) $existing->user_id !== (int) $owner->id
            || $existing->direction !== $direction
            || bccomp($this->money($existing->amount), $amount, 2) !== 0
        ) {
            Log::warning('VfdMove: reference reused with different details', ['reference' => $existing->reference, 'user_id' => $owner->id]);

            throw new \InvalidArgumentException('This reference was already used for a different transfer.');
        }

        return $existing->isPending() ? $this->recheck($existing) : $existing;
    }

    /** Nothing was sent to VFD. Recorded as failed for the audit trail. */
    private function rejected(array $base, string $reason): VfdTransfer
    {
        Log::warning('VfdMove: rejected before sending', [
            'reference' => $base['reference'],
            'user_id' => $base['user_id'],
            'reason' => $reason,
        ]);

        try {
            return VfdTransfer::create($base + ['status' => VfdTransfer::FAILED, 'failure_reason' => $reason]);
        } catch (UniqueConstraintViolationException $e) {
            return VfdTransfer::where('reference', $base['reference'])->firstOrFail();
        }
    }

    private function ownAccount(User $user, bool $allowInactive = false): string
    {
        if (empty($user->vfd_account_number)) {
            throw new \DomainException('Customer has no VFD account.');
        }

        if (!$allowInactive && $user->status !== 'active') {
            throw new \DomainException('Customer account is not active.');
        }

        return (string) $user->vfd_account_number;
    }

    private function pool(string $customerAccount): string
    {
        $pool = (string) config('vfd.corporate_account');

        // Only test accounts get here while VFD is off (run() refuses everyone else).
        if ($pool === '' && !config('vfd.enabled')) {
            return '0000000000';
        }

        if ($pool === '' || $pool === $customerAccount) {
            Log::critical('VfdMove: corporate account not configured correctly');

            throw new \DomainException('Corporate account not configured.');
        }

        return $pool;
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
