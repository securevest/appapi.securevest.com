<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AmlAlert;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Rule-based AML transaction monitoring.
 *
 * evaluate() checks one customer's recent NGN activity against each rule and
 * returns only the alerts that are new (duplicates are blocked by the
 * user_id + rule + window_key unique index).
 */
class TransactionMonitoringService
{
    public function evaluate(User $user): Collection
    {
        $created = collect();

        foreach ([
            fn () => $this->checkLargeTransactions($user),
            fn () => $this->checkStructuring($user),
            fn () => $this->checkPassThrough($user),
            fn () => $this->checkVelocity($user),
            fn () => $this->checkFrequency($user),
        ] as $check) {
            try {
                $created = $created->merge($check());
            } catch (\Throwable $e) {
                // One failing rule must not stop the others.
                report($e);
            }
        }

        return $created;
    }

    private function recent(User $user, int $hours)
    {
        return Transaction::where('user_id', $user->id)
            ->where('currency', 'NGN')
            ->where('status', 'successful')
            ->where('created_at', '>=', now()->subHours($hours));
    }

    private function checkLargeTransactions(User $user): Collection
    {
        $threshold = config('aml.large_transaction');
        $created = collect();

        $large = $this->recent($user, 24)
            ->where('amount', '>=', $threshold)
            ->get(['id', 'type', 'amount', 'reference', 'created_at']);

        foreach ($large as $txn) {
            $alert = $this->raise($user, 'large_transaction', 'medium', 'txn:' . $txn->id,
                sprintf('Single %s of ₦%s (threshold ₦%s)', $txn->type, number_format($txn->amount, 2), number_format($threshold)),
                ['transaction_id' => $txn->id, 'reference' => $txn->reference, 'amount' => (float) $txn->amount, 'type' => $txn->type],
            );

            if ($alert) {
                $created->push($alert);
            }
        }

        return $created;
    }

    private function checkStructuring(User $user): Collection
    {
        $cfg = config('aml.structuring');
        $lower = $cfg['threshold'] * ($cfg['band_percent'] / 100);

        $hits = $this->recent($user, $cfg['window_hours'])
            ->where('amount', '>=', $lower)
            ->where('amount', '<', $cfg['threshold'])
            ->get(['id', 'type', 'amount']);

        if ($hits->count() < $cfg['min_count']) {
            return collect();
        }

        $alert = $this->raise($user, 'structuring', 'high', 'day:' . now()->format('Y-m-d'),
            sprintf('%d transactions just below ₦%s in %dh (total ₦%s)',
                $hits->count(), number_format($cfg['threshold']), $cfg['window_hours'], number_format($hits->sum('amount'), 2)),
            ['transaction_ids' => $hits->pluck('id')->all(), 'count' => $hits->count(), 'total' => (float) $hits->sum('amount')],
        );

        return collect($alert ? [$alert] : []);
    }

    private function checkPassThrough(User $user): Collection
    {
        $cfg = config('aml.pass_through');

        $credits = (float) $this->recent($user, $cfg['window_hours'])->where('type', 'credit')->sum('amount');

        if ($credits < $cfg['min_credits']) {
            return collect();
        }

        $debits = (float) $this->recent($user, $cfg['window_hours'])->where('type', 'debit')->sum('total_amount');

        if ($debits < $credits * $cfg['out_ratio']) {
            return collect();
        }

        $alert = $this->raise($user, 'pass_through', 'high', 'day:' . now()->format('Y-m-d'),
            sprintf('₦%s received and ₦%s sent out within %dh', number_format($credits, 2), number_format($debits, 2), $cfg['window_hours']),
            ['credits' => $credits, 'debits' => $debits, 'ratio' => round($debits / $credits, 2)],
        );

        return collect($alert ? [$alert] : []);
    }

    private function checkVelocity(User $user): Collection
    {
        $cfg = config('aml.velocity');

        $last24 = (float) $this->recent($user, 24)->sum('amount');

        if ($last24 < $cfg['min_amount']) {
            return collect();
        }

        $baselineTotal = (float) Transaction::where('user_id', $user->id)
            ->where('currency', 'NGN')
            ->where('status', 'successful')
            ->whereBetween('created_at', [now()->subDays($cfg['baseline_days'] + 1), now()->subDay()])
            ->sum('amount');

        $dailyAverage = $baselineTotal / $cfg['baseline_days'];

        if ($dailyAverage > 0 && $last24 < $dailyAverage * $cfg['multiplier']) {
            return collect();
        }

        $summary = $dailyAverage > 0
            ? sprintf('₦%s in 24h vs ₦%s daily average (%.1fx)', number_format($last24, 2), number_format($dailyAverage, 2), $last24 / $dailyAverage)
            : sprintf('₦%s in 24h with no activity in the previous %d days', number_format($last24, 2), $cfg['baseline_days']);

        $alert = $this->raise($user, 'velocity', 'medium', 'day:' . now()->format('Y-m-d'), $summary,
            ['last_24h' => $last24, 'daily_average' => round($dailyAverage, 2)],
        );

        return collect($alert ? [$alert] : []);
    }

    private function checkFrequency(User $user): Collection
    {
        $max = config('aml.frequency.max_per_hour');

        $count = $this->recent($user, 1)->count();

        if ($count <= $max) {
            return collect();
        }

        $alert = $this->raise($user, 'frequency', 'medium', 'hour:' . now()->format('Y-m-d-H'),
            sprintf('%d transactions in the last hour (limit %d)', $count, $max),
            ['count' => $count],
        );

        return collect($alert ? [$alert] : []);
    }

    /**
     * Creates the alert if it doesn't exist yet. Returns it only if new.
     */
    private function raise(User $user, string $rule, string $severity, string $windowKey, string $summary, array $details): ?AmlAlert
    {
        $alert = AmlAlert::firstOrCreate(
            ['user_id' => $user->id, 'rule' => $rule, 'window_key' => $windowKey],
            ['severity' => $severity, 'summary' => $summary, 'details' => $details, 'status' => 'open'],
        );

        if (!$alert->wasRecentlyCreated) {
            return null;
        }

        ActivityLogger::log(
            userId: $user->id,
            action: 'aml_alert_raised',
            description: "AML alert ({$rule}, {$severity}): {$summary}",
            metadata: ['aml_alert_id' => $alert->id],
            subject: $alert,
        );

        return $alert;
    }

    /**
     * Emails every active compliance admin (and AML_ALERT_EMAIL, if set)
     * a summary of newly raised alerts. Contains no BVN, NIN or balances.
     */
    public function notify(Collection $alerts): void
    {
        if ($alerts->isEmpty()) {
            return;
        }

        $recipients = Admin::where('role', 'compliance')->where('is_active', true)->pluck('email');

        if ($extra = config('aml.alert_email')) {
            $recipients->push($extra);
        }

        $recipients = $recipients->unique()->values();

        if ($recipients->isEmpty()) {
            Log::critical('AML alerts raised but no compliance admin or AML_ALERT_EMAIL to notify.', [
                'alert_ids' => $alerts->pluck('id')->all(),
            ]);
            return;
        }

        $lines = ["SecureVest transaction monitoring raised " . $alerts->count() . " new alert(s):\n"];

        foreach ($alerts as $alert) {
            $lines[] = sprintf('- #%d [%s] %s: user %s: %s',
                $alert->id, strtoupper($alert->severity), $alert->rule, $alert->user?->username ?? $alert->user_id, $alert->summary);
        }

        $lines[] = "\nReview them in the admin dashboard. Do not contact or alert the customer (tipping off).";

        try {
            Mail::raw(implode("\n", $lines), function ($message) use ($recipients, $alerts) {
                $message->to($recipients->all())
                    ->subject(($alerts->contains('severity', 'high') ? '[HIGH] ' : '') . 'SecureVest AML alerts: ' . $alerts->count() . ' new');
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }
}