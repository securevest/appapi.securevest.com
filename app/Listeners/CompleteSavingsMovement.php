<?php

namespace App\Listeners;

use App\Events\VfdTransferSettled;
use App\Models\SavingsMovement;
use App\Services\SavingsFunding;

/**
 * When a savings transfer at VFD settles (in the request, or later through
 * vfd:settle-pending), finish the savings side:
 *   IN:  credit the plan, or return the money to the wallet
 *   OUT: credit the wallet, or restore the plan
 *
 * Doesn't take WalletLock: the request that started the transfer may still
 * hold it. The finishing steps are protected by row locks and only run once.
 */
class CompleteSavingsMovement
{
    public function __construct(private SavingsFunding $funding) {}

    public function handle(VfdTransferSettled $event): void
    {
        $transfer = $event->transfer;

        if (!in_array($transfer->purpose, [SavingsFunding::PURPOSE_IN, SavingsFunding::PURPOSE_OUT], true)) {
            return;
        }

        $movement = SavingsMovement::where('reference', $transfer->reference)->first();

        if ($movement) {
            $this->funding->settle($movement, $transfer);
        }
    }
}