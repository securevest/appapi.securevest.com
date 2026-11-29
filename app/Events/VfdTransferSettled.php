<?php

namespace App\Events;

use App\Models\VfdTransfer;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired once when a VFD transfer moves from pending to successful or failed.
 * Savings and transfer code (pieces 4 and 5) listen for it to finish their
 * side of the operation: credit, release or refund.
 */
class VfdTransferSettled
{
    use Dispatchable;

    public function __construct(public VfdTransfer $transfer)
    {
    }
}