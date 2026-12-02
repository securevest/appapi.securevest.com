<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProfitReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Finance and super admin.
 *
 *   GET admin/profit          ?from=YYYY-MM-DD&to=YYYY-MM-DD&service=all|bills|transfers|conversion&page=1
 *                             totals, by service, by day, and the records behind them
 *   GET admin/profit/export   same filters, as CSV
 *
 * Defaults: the last 7 days, all services.
 */
class AdminProfitController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private ProfitReport $report) {}

    public function index(Request $request)
    {
        [$from, $to, $services, $service] = $this->filters($request);
        $page = max(1, (int) $request->query('page', 1));
        $items = $this->report->items($from, $to, $services, $page, self::PER_PAGE);

        return response()->json([
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'service' => $service],
            'summary' => $this->report->summary($from, $to, $services),
            'items' => $items['items'],
            'pagination' => [
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'total' => $items['total'],
                'last_page' => max(1, (int) ceil($items['total'] / self::PER_PAGE)),
            ],
        ]);
    }

    public function export(Request $request)
    {
        [$from, $to, $services, $service] = $this->filters($request);
        $name = "securevest-profit-{$from->toDateString()}-to-{$to->toDateString()}" . ($service === 'all' ? '' : "-{$service}") . '.csv';

        return response()->streamDownload(function () use ($from, $to, $services) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Completed', 'Service', 'Reference', 'Description', 'Customer', 'Amount (NGN)', 'Profit (NGN)']);

            $this->report->each($from, $to, $services, function (array $r) use ($out) {
                fputcsv($out, [
                    Carbon::parse($r['completed_at'])->timezone(config('app.timezone'))->format('Y-m-d H:i'),
                    $r['service'],
                    $r['reference'],
                    $r['description'],
                    $r['customer'] ? '@' . $r['customer'] : '',
                    number_format($r['amount'], 2, '.', ''),
                    number_format($r['profit'], 2, '.', ''),
                ]);
            });

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }

    /** @return array{0: Carbon, 1: Carbon, 2: string[], 3: string} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'service' => ['nullable', Rule::in(array_merge(['all'], ProfitReport::SERVICES))],
        ]);

        $tz = config('app.timezone');
        $to = isset($data['to']) ? Carbon::createFromFormat('Y-m-d', $data['to'], $tz)->endOfDay() : Carbon::now($tz)->endOfDay();
        $from = isset($data['from']) ? Carbon::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay() : $to->copy()->subDays(6)->startOfDay();

        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => ['The start date must be on or before the end date.']]);
        }

        if ($from->diffInDays($to) >= ProfitReport::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => ['Choose a range of at most ' . ProfitReport::MAX_DAYS . ' days.']]);
        }

        $service = $data['service'] ?? 'all';

        return [$from, $to, $service === 'all' ? ProfitReport::SERVICES : [$service], $service];
    }
}
