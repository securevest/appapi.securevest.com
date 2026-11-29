<?php

namespace App\Listeners;

use App\Events\VfdTransferSettled;
use App\Models\TransferOrder;
use App\Services\TransferService;

/**
 * Finishes the SecureVest side when a transfer (or its fee sweep) settles at
 * VFD, in the request or later through vfd:settle-pending. Database only:
 * row locks protect it, and every step runs once.
 */
class SettleTransferOrder
{
    public function __construct(private TransferService $transfers) {}

    public function handle(VfdTransferSettled $event): void
    {
        $transfer = $event->transfer;

        if (in_array($transfer->purpose, TransferService::PURPOSES, true)) {
            $order = TransferOrder::where('reference', $transfer->reference)->first();

            if ($order) {
                $this->transfers->settle($order, $transfer);
            }

            return;
        }

        if ($transfer->purpose === TransferService::PURPOSE_FEE) {
            $order = TransferOrder::where('fee_reference', $transfer->reference)->first();

            if ($order) {
                $this->transfers->settleFee($order, $transfer);
            }
        }
    }
}