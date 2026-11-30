<?php

namespace App\Listeners;

use App\Events\VfdTransferSettled;
use App\Models\BillPayment;
use App\Services\Bills\BillPaymentService;

/**
 * When VFD settles a bill payment or refund that was left pending, finish it.
 *
 * Payments: only 'reserved' ones (the request gave up waiting) are touched,
 * never 'charging' ones (the request is still handling them itself).
 */
class SettleBillPayment
{
    public function __construct(private BillPaymentService $bills) {}

    public function handle(VfdTransferSettled $event): void
    {
        $transfer = $event->transfer;

        if ($transfer->purpose === BillPaymentService::PURPOSE_PAYMENT) {
            $bill = BillPayment::where('vfd_reference', $transfer->reference)
                ->where('status', BillPayment::RESERVED)
                ->first();

            if ($bill) {
                $this->bills->settlePayment($bill, $transfer);
            }

            return;
        }

        if ($transfer->purpose === BillPaymentService::PURPOSE_REFUND && $transfer->isSuccessful()) {
            $bill = BillPayment::where('refund_vfd_reference', $transfer->reference)
                ->where('status', BillPayment::REFUND_PENDING)
                ->first();

            if ($bill) {
                $this->bills->reverseLocal($bill, (string) $bill->failure_reason, [BillPayment::REFUND_PENDING]);
            }
        }
    }
}
