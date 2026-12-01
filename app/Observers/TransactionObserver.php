<?php

namespace App\Observers;

use App\Models\Transaction;
use App\Models\UserNotification;
use App\Services\CustomerNotifier;

/**
 * Every successful money movement tells the customer: transfers in and out,
 * bills, savings, card payments, conversions and refunds all go through
 * the ledger, so one observer covers them all.
 *
 * Notified once: when a transaction is created as successful, or when it
 * later becomes successful.
 */
class TransactionObserver
{
    public function created(Transaction $tx): void
    {
        if ($tx->status === 'successful') {
            $this->notify($tx);
        }
    }

    public function updated(Transaction $tx): void
    {
        if ($tx->wasChanged('status') && $tx->status === 'successful' && $tx->getOriginal('status') !== 'successful') {
            $this->notify($tx);
        }
    }

    private function notify(Transaction $tx): void
    {
        $credit = $tx->type === 'credit';
        $amount = CustomerNotifier::money($credit ? $tx->amount : ($tx->total_amount ?: $tx->amount), $tx->currency ?: 'NGN');
        $category = $tx->category?->name;
        $narration = trim((string) $tx->narration);

        $title = $category ?: ($credit ? 'Money received' : 'Money sent');

        $body = $credit
            ? "{$amount} was added to your wallet."
            : "{$amount} was taken from your wallet.";

        if ($narration !== '') {
            $body .= ' ' . $narration;
        }

        CustomerNotifier::send(
            (int) $tx->user_id,
            $credit ? UserNotification::MONEY_IN : UserNotification::MONEY_OUT,
            $title,
            $body,
            ['transaction_id' => $tx->id, 'reference' => $tx->reference],
        );
    }
}
