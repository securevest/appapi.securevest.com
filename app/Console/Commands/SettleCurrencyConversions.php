<?php

namespace App\Console\Commands;

use App\Models\CurrencyConversion;
use App\Services\CurrencyConversionService;
use Illuminate\Console\Command;

/**
 * Safety net for conversions still 'reserved' a few minutes after they
 * started: asks VFD, then completes or reverses them. Never sent to VFD after
 * 10 minutes = reversed.
 */
class SettleCurrencyConversions extends Command
{
    protected $signature = 'fx:settle-conversions';

    protected $description = 'Finish Naira/dollar conversions still waiting for VFD';

    public function handle(CurrencyConversionService $conversions): int
    {
        $rows = CurrencyConversion::where('status', CurrencyConversion::RESERVED)
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('id')
            ->limit(200)
            ->get();

        $settled = 0;

        foreach ($rows as $conversion) {
            try {
                $conversions->settleReserved($conversion);

                if ($conversion->fresh()->status !== CurrencyConversion::RESERVED) {
                    $settled++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->info("Checked {$rows->count()}, settled {$settled}.");

        return self::SUCCESS;
    }
}
