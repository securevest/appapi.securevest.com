<?php

namespace App\Listeners;

use App\Events\VfdTransferSettled;
use App\Models\SavingsMovement;
use App\Services\SavingsFunding;

/**
 * When a savings transfer at VFD settles (in the request, or later through
 * vfd:settle-pending), finish the savings side: credit the plan, or return
 * the money to the wallet.
 *
 * Doesn't take WalletLock: the request that started the transfer may still
 * hold it. complete() and reverse() are protected by row locks and only run once.
 */
class CompleteSavingsMovement
{
    public function __construct(private SavingsFunding $funding) {}

    public function handle(VfdTransferSettled $event): void
    {
        $transfer = $event->transfer;

        if ($transfer->purpose !== SavingsFunding::PURPOSE_IN) {
            return;
        }

        $movement = SavingsMovement::where('reference', $transfer->reference)->first();

        if ($movement) {
            $this->funding->settle($movement, $transfer);
        }
    }
}