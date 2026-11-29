<?php

namespace App\Listeners;

use App\Events\VfdTransferSettled;
use App\Models\CurrencyConversion;
use App\Services\CurrencyConversionService;

/**
 * When VFD settles a conversion move that was left pending, finish the
 * conversion: credit the other currency, or return what was taken.
 * Safe to run more than once: only 'reserved' conversions are touched.
 */
class SettleCurrencyConversion
{
    public function __construct(private CurrencyConversionService $conversions) {}

    public function handle(VfdTransferSettled $event): void
    {
        $transfer = $event->transfer;

        if ($transfer->purpose !== CurrencyConversionService::PURPOSE) {
            return;
        }

        $conversion = CurrencyConversion::where('vfd_reference', $transfer->reference)->first();

        if ($conversion) {
            $this->conversions->settle($conversion, $transfer);
        }
    }
}
