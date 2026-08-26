<?php

namespace App\Console\Commands;

use App\Models\BillPayment;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\ActivityLogger;
use App\Services\DataStationService;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class ResolvePendingBillPayments extends Command
{
    protected $signature = 'bills:resolve-pending';
    protected $description = 'Check DataStation for the real outcome of bill payments left pending due to ambiguous timeouts.';

    public function handle(DataStationService $dataStation): int
    {
        // Only check payments old enough that DataStation would have
        // resolved them one way or another (avoids checking something
        // that's genuinely still mid-flight seconds ago).
        $pending = BillPayment::where('status', 'pending')
            ->where('created_at', '<=', now()->subMinutes(2))
            ->get();

        $this->info("Found {$pending->count()} pending bill payment(s) to resolve.");

        foreach ($pending as $payment) {
            $this->resolveOne($payment);
        }

        return self::SUCCESS;
    }

    private function resolveOne(BillPayment $payment): void
    {
        // Query DataStation's own transaction endpoint for this type,
        // matching by mobile_number/meter_number/smart_card and amount
        // and timestamp, since we don't have DataStation's internal ID
        // for a request that never returned successfully to us.
        $endpoint = match ($payment->type) {
            'airtime' => 'topup',
            'data' => 'data',
            'electricity' => 'billpayment',
            'cable' => 'cablesub',
        };

        $response = Http::withHeaders([
            'Authorization' => 'Token ' . config('services.datastation.token'),
        ])->get(config('services.datastation.base_url') . "/{$endpoint}/");

        if (!$response->successful()) {
            $this->warn("Could not reach DataStation to resolve bill_payment #{$payment->id}. Will retry next run.");
            return;
        }

        $records = $response->json();
        $match = collect($records)->first(function ($r) use ($payment) {
            $recipientField = $r['mobile_number'] ?? $r['meter_number'] ?? $r['smart_card_number'] ?? null;
            return $recipientField === $payment->recipient
                && abs((float) ($r['create_date'] ? strtotime($r['create_date']) : 0) - $payment->created_at->timestamp) < 300;
        });

        if (!$match) {
            // Still no trace of it on DataStation's side after 2+ minutes —
            // treat as genuinely failed and refund.
            $this->refund($payment, 'No matching transaction found on provider side.');
            return;
        }

        if (($match['Status'] ?? null) === 'successful') {
            $payment->forceFill([
                'status' => 'successful',
                'provider_reference' => $match['ident'] ?? null,
                'provider_response' => $match,
            ])->save();

            ActivityLogger::log(
                userId: $payment->user_id,
                action: 'bill_payment_resolved',
                description: "Pending bill payment #{$payment->id} confirmed successful via reconciliation",
                metadata: ['bill_payment_id' => $payment->id],
            );
        } else {
            $this->refund($payment, 'Provider confirmed transaction failed.');
        }
    }

    private function refund(BillPayment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason) {
            $user = \App\Models\User::where('id', $payment->user_id)->lockForUpdate()->first();
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore + $payment->amount;
            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $payment->forceFill(['status' => 'failed'])->save();

            $category = TransactionCategory::where('slug', 'bills')->first();
            $refundTxn = Transaction::create([
                'reference' => 'REFUND-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $payment->amount,
                'fee' => 0,
                'total_amount' => $payment->amount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Refund: {$reason}",
            ]);

            app(TransactionHashService::class)->chainAndSave($refundTxn);
        });

        ActivityLogger::log(
            userId: $payment->user_id,
            action: 'bill_payment_refunded',
            description: "Pending bill payment #{$payment->id} refunded via reconciliation: {$reason}",
            metadata: ['bill_payment_id' => $payment->id],
        );
    }
}