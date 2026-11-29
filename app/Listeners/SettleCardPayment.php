<?php

namespace App\Listeners;

use App\Events\VfdTransferSettled;
use App\Models\CardOperation;
use App\Services\Cards\CardMoneyService;

/**
 * When VFD settles a card payment or refund that was left pending, finish it.
 *
 * Payments: only 'reserved' ones (the request gave up waiting) are touched,
 * never 'charging' ones (the request is still handling them itself).
 */
class SettleCardPayment
{
    public function __construct(private CardMoneyService $money) {}

    public function handle(VfdTransferSettled $event): void
    {
        $transfer = $event->transfer;

        if ($transfer->purpose === CardMoneyService::PURPOSE_PAYMENT) {
            $op = CardOperation::where('vfd_reference', $transfer->reference)
                ->where('status', CardOperation::RESERVED)
                ->first();

            if ($op) {
                $this->money->settlePayment($op, $transfer);
            }

            return;
        }

        if ($transfer->purpose === CardMoneyService::PURPOSE_REFUND && $transfer->isSuccessful()) {
            $op = CardOperation::where('refund_vfd_reference', $transfer->reference)
                ->where('status', CardOperation::REFUND_PENDING)
                ->first();

            if ($op) {
                $this->money->reverseLocal($op, (string) $op->failure_reason, [CardOperation::REFUND_PENDING]);
            }
        }
    }
}
