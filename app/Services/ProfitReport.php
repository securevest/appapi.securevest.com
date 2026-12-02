<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\CurrencyConversion;
use App\Models\TransferOrder;
use App\Models\User;
use App\Support\TestAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What SecureVest earned, from the profit saved on each completed record:
 *
 *   bills        bill_payments.profit          (price - provider cost)
 *   transfers    transfer_orders.profit        (SecureVest fee on bank transfers)
 *   conversion   currency_conversions.profit   (against finance's cost rate)
 *
 * Dates are by when the record completed, in the app's time zone.
 */
class ProfitReport
{
    public const SERVICES = ['bills', 'transfers', 'conversion'];

    /** Longest range a report can cover. */
    public const MAX_DAYS = 366;

    /** Totals, by service and by day. */
    public function summary(Carbon $from, Carbon $to, array $services): array
    {
        $byService = array_fill_keys(self::SERVICES, 0.0);
        $counts = array_fill_keys(self::SERVICES, 0);
        $days = [];

        for ($d = $from->copy()->startOfDay(); $d->lte($to); $d->addDay()) {
            $days[$d->toDateString()] = array_fill_keys(self::SERVICES, 0.0);
        }

        foreach ($services as $service) {
            $this->query($service, $from, $to)
                ->select(['completed_at', 'profit'])
                ->orderBy('id')
                ->chunk(2000, function ($rows) use ($service, &$byService, &$counts, &$days) {
                    foreach ($rows as $row) {
                        $profit = (float) $row->profit;
                        $day = $row->completed_at->copy()->timezone(config('app.timezone'))->toDateString();

                        $byService[$service] += $profit;
                        $counts[$service]++;

                        if (isset($days[$day])) {
                            $days[$day][$service] += $profit;
                        }
                    }
                });
        }

        $daily = [];

        foreach ($days as $date => $values) {
            $values = array_map(fn ($v) => round($v, 2), $values);
            $daily[] = ['date' => $date] + $values + ['total' => round(array_sum($values), 2)];
        }

        $byService = array_map(fn ($v) => round($v, 2), $byService);

        return [
            'total' => round(array_sum($byService), 2),
            'count' => array_sum($counts),
            'by_service' => $byService,
            'counts' => $counts,
            'daily' => $daily,
        ];
    }

    /**
     * The records behind the totals, newest first.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function items(Carbon $from, Carbon $to, array $services, int $page, int $perPage): array
    {
        $needed = $page * $perPage;
        $rows = [];
        $total = 0;

        foreach ($services as $service) {
            $query = $this->query($service, $from, $to);
            $total += (clone $query)->count();

            foreach ($query->orderByDesc('completed_at')->orderByDesc('id')->limit($needed)->get() as $row) {
                $rows[] = $this->row($service, $row);
            }
        }

        usort($rows, fn ($a, $b) => strcmp($b['completed_at'], $a['completed_at']));
        $rows = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return ['items' => $this->withCustomers($rows), 'total' => $total];
    }

    /** Every record, for the CSV export. */
    public function each(Carbon $from, Carbon $to, array $services, callable $callback, int $limit = 50000): void
    {
        $sent = 0;

        foreach ($services as $service) {
            $this->query($service, $from, $to)
                ->orderBy('completed_at')
                ->orderBy('id')
                ->chunk(1000, function ($chunk) use ($service, $callback, &$sent, $limit) {
                    $rows = $this->withCustomers($chunk->map(fn ($r) => $this->row($service, $r))->all());

                    foreach ($rows as $row) {
                        if ($sent++ >= $limit) {
                            return false;
                        }

                        $callback($row);
                    }
                });
        }
    }

    private function query(string $service, Carbon $from, Carbon $to): Builder
    {
        $range = [$from->copy()->utc(), $to->copy()->utc()];

        return match ($service) {
            'bills' => BillPayment::query()
                ->where('status', BillPayment::COMPLETED)
                ->whereNotNull('profit')
                ->whereNotIn('user_id', TestAccounts::ids())
                ->whereBetween('completed_at', $range),

            'transfers' => TransferOrder::query()
                ->where('status', TransferOrder::SUCCESSFUL)
                ->where('kind', 'bank')
                ->whereNotNull('profit')
                ->whereNotIn('user_id', TestAccounts::ids())
                ->whereBetween('completed_at', $range),

            'conversion' => CurrencyConversion::query()
                ->where('status', CurrencyConversion::COMPLETED)
                ->whereNotNull('profit')
                ->whereNotIn('user_id', TestAccounts::ids())
                ->whereBetween('completed_at', $range),
        };
    }

    private function row(string $service, $r): array
    {
        $what = match ($service) {
            'bills' => ucfirst((string) $r->type) . ($r->provider ? ' · ' . $r->provider : ''),
            'transfers' => 'Bank transfer' . ($r->bank_name ? ' · ' . $r->bank_name : ''),
            'conversion' => $r->direction === CurrencyConversion::NGN_TO_USD ? 'Naira to dollars' : 'Dollars to naira',
        };

        return [
            'service' => $service,
            'reference' => (string) $r->reference,
            'description' => $what,
            'user_id' => (int) $r->user_id,
            'amount' => (float) ($service === 'conversion' ? $r->ngn_amount : $r->amount),
            'profit' => round((float) $r->profit, 2),
            'completed_at' => $r->completed_at->toIso8601String(),
        ];
    }

    private function withCustomers(array $rows): array
    {
        $names = User::whereIn('id', array_unique(array_column($rows, 'user_id')))->pluck('username', 'id');

        return array_map(fn ($r) => $r + ['customer' => $names[$r['user_id']] ?? null], $rows);
    }
}
