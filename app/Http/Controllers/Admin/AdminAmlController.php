<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AmlAlert;
use App\Models\AmlAlertAction;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CustomerRiskScoringService;
use App\Services\TransactionMonitoringService;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * AML case management for the MLCO (compliance) and super admins.
 *
 * Every status change is written to aml_alert_actions (append-only), and
 * every request is also recorded in admin_audit_logs by LogAdminAction.
 */
class AdminAmlController extends Controller
{
    private const OPEN_STATUSES = ['open', 'under_review'];

    public function __construct(
        private CustomerRiskScoringService $scoring,
        private TransactionMonitoringService $monitoring,
    ) {}

    /**
     * GET /api/admin/aml/summary
     */
    public function summary()
    {
        $byStatus = AmlAlert::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $customersByRisk = User::selectRaw('COALESCE(risk_override_level, risk_level) as level, COUNT(*) as total')
            ->groupBy('level')
            ->pluck('total', 'level');

        return response()->json([
            'alerts' => [
                'open' => (int) ($byStatus['open'] ?? 0),
                'under_review' => (int) ($byStatus['under_review'] ?? 0),
                'escalated' => (int) ($byStatus['escalated'] ?? 0),
                'dismissed' => (int) ($byStatus['dismissed'] ?? 0),
                'open_high' => AmlAlert::whereIn('status', self::OPEN_STATUSES)->where('severity', 'high')->count(),
                'raised_last_7_days' => AmlAlert::where('created_at', '>=', now()->subDays(7))->count(),
                'escalated_last_30_days' => AmlAlert::where('escalated_at', '>=', now()->subDays(30))->count(),
            ],
            'customers_by_risk' => [
                'low' => (int) ($customersByRisk['low'] ?? 0),
                'medium' => (int) ($customersByRisk['medium'] ?? 0),
                'high' => (int) ($customersByRisk['high'] ?? 0),
                'unrated' => (int) ($customersByRisk[''] ?? 0),
            ],
        ]);
    }

    /**
     * GET /api/admin/aml/alerts?status=&severity=&rule=&user_id=&from=&to=
     */
    public function index(Request $request)
    {
        $alerts = $this->filtered($request)
            ->with(['user:id,username,first_name,last_name,email', 'reviewer:id,name,email'])
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json(['alerts' => $alerts]);
    }

    /**
     * GET /api/admin/aml/alerts/{amlAlert}
     * The full case: alert, customer with risk rating, the transactions
     * behind the alert, and the decision history.
     */
    public function show(AmlAlert $amlAlert)
    {
        $amlAlert->load(['reviewer:id,name,email', 'actions']);

        $customer = User::withTrashed()->find($amlAlert->user_id);
        $customer?->makeVisible(User::RISK_FIELDS)->append('effective_risk_level');

        return response()->json([
            'alert' => $amlAlert,
            'customer' => $customer,
            'transactions' => $this->relatedTransactions($amlAlert),
        ]);
    }

    public function review(Request $request, AmlAlert $amlAlert)
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);

        return $this->transition($request, $amlAlert, 'under_review', ['open'], $data['notes'] ?? null);
    }

    public function dismiss(Request $request, AmlAlert $amlAlert)
    {
        $data = $request->validate(['notes' => ['required', 'string', 'min:10', 'max:2000']]);

        return $this->transition($request, $amlAlert, 'dismissed', self::OPEN_STATUSES, $data['notes']);
    }

    public function escalate(Request $request, AmlAlert $amlAlert)
    {
        $data = $request->validate([
            'notes' => ['required', 'string', 'min:10', 'max:2000'],
            'vfd_reference' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->transition(
            $request, $amlAlert, 'escalated', self::OPEN_STATUSES, $data['notes'],
            array_filter(['vfd_reference' => $data['vfd_reference'] ?? null]),
        );
    }

    /**
     * POST /api/admin/users/{user}/risk-override
     * { level: "low" | "medium" | "high" | null, reason }
     * null clears the override so the calculated rating applies again.
     */
    public function riskOverride(Request $request, User $user)
    {
        $data = $request->validate([
            'level' => ['present', 'nullable', Rule::in(AmlAlert::SEVERITIES)],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $admin = $request->user();
        $previous = $user->risk_override_level;
        $level = $data['level'];

        $user->forceFill([
            'risk_override_level' => $level,
            'risk_override_reason' => $level ? $data['reason'] : null,
            'risk_override_by' => $level ? $admin->id : null,
            'risk_override_at' => $level ? now() : null,
        ])->saveQuietly();

        ActivityLogger::log(
            userId: $user->id,
            action: $level ? 'risk_override_set' : 'risk_override_cleared',
            description: "Admin {$admin->email} " . ($level ? "set risk rating to {$level}" : 'cleared the risk override') . ": {$data['reason']}",
            request: $request,
            metadata: ['from' => $previous, 'to' => $level, 'admin_id' => $admin->id],
        );

        $user->makeVisible(User::RISK_FIELDS)->append('effective_risk_level');

        return response()->json([
            'message' => $level ? 'Risk rating override saved.' : 'Risk rating override cleared.',
            'user' => $user,
        ]);
    }

    /**
     * GET /api/admin/aml/alerts/export  (same filters as the list)
     */
    public function export(Request $request)
    {
        $query = $this->filtered($request)
            ->with(['user:id,username,first_name,last_name', 'reviewer:id,email', 'actions'])
            ->orderBy('id');

        $filename = 'securevest-aml-alerts-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows ₦ correctly

            fputcsv($out, [
                'Alert ID', 'Raised at', 'Rule', 'Severity', 'Status', 'Summary',
                'Customer ID', 'Username', 'Customer name',
                'Last reviewed by', 'Last reviewed at', 'Escalated at', 'Latest notes',
                'Details', 'Decision history',
            ]);

            $query->chunk(500, function ($alerts) use ($out) {
                foreach ($alerts as $alert) {
                    $history = $alert->actions->map(fn (AmlAlertAction $a) => sprintf(
                        '%s | %s | %s -> %s | %s%s',
                        $a->created_at?->format('Y-m-d H:i'),
                        $a->admin_email,
                        $a->from_status,
                        $a->to_status,
                        $a->notes,
                        !empty($a->metadata['vfd_reference']) ? ' | VFD ref ' . $a->metadata['vfd_reference'] : '',
                    ))->implode(' || ');

                    fputcsv($out, Csv::row([
                        $alert->id,
                        $alert->created_at,
                        $alert->rule,
                        $alert->severity,
                        $alert->status,
                        $alert->summary,
                        $alert->user_id,
                        $alert->user?->username,
                        trim(($alert->user?->first_name ?? '') . ' ' . ($alert->user?->last_name ?? '')),
                        $alert->reviewer?->email,
                        $alert->reviewed_at,
                        $alert->escalated_at,
                        $alert->review_notes,
                        $alert->details,
                        $history,
                    ]));
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function transition(
        Request $request,
        AmlAlert $alert,
        string $to,
        array $allowedFrom,
        ?string $notes,
        array $metadata = [],
    ) {
        $admin = $request->user();

        $updated = DB::transaction(function () use ($alert, $to, $allowedFrom, $notes, $metadata, $admin) {
            $locked = AmlAlert::whereKey($alert->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, $allowedFrom, true)) {
                throw ValidationException::withMessages([
                    'status' => ["This alert is {$locked->status} and cannot be moved to " . str_replace('_', ' ', $to) . '.'],
                ]);
            }

            $from = $locked->status;

            $locked->forceFill([
                'status' => $to,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_notes' => $notes ?? $locked->review_notes,
                'escalated_at' => $to === 'escalated' ? now() : $locked->escalated_at,
            ])->save();

            AmlAlertAction::create([
                'aml_alert_id' => $locked->id,
                'admin_id' => $admin->id,
                'admin_email' => $admin->email,
                'from_status' => $from,
                'to_status' => $to,
                'notes' => $notes,
                'metadata' => $metadata ?: null,
            ]);

            return $locked;
        });

        ActivityLogger::log(
            userId: $updated->user_id,
            action: "aml_alert_{$to}",
            description: "Admin {$admin->email} moved AML alert #{$updated->id} to {$to}",
            request: $request,
            metadata: ['aml_alert_id' => $updated->id, 'admin_id' => $admin->id],
            subject: $updated,
        );

        // Dismissing or escalating changes the customer's risk score.
        if (in_array($to, ['dismissed', 'escalated'], true) && $updated->user) {
            try {
                if ($riskAlert = $this->scoring->assess($updated->user)) {
                    $this->monitoring->notify(collect([$riskAlert]));
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'message' => 'Alert moved to ' . str_replace('_', ' ', $to) . '.',
            'alert' => $updated->fresh(['reviewer:id,name,email', 'actions']),
        ]);
    }

    private function filtered(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(AmlAlert::STATUSES)],
            'severity' => ['nullable', Rule::in(AmlAlert::SEVERITIES)],
            'rule' => ['nullable', Rule::in(AmlAlert::RULES)],
            'user_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $query = AmlAlert::query();

        foreach (['status', 'severity', 'rule', 'user_id'] as $field) {
            if (!empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        if (!empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }

        if (!empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }

        return $query;
    }

    /**
     * The transactions behind an alert: the ones it names, or, for rules
     * based on totals, the customer's NGN transactions in the 24 hours
     * before the alert was raised.
     */
    private function relatedTransactions(AmlAlert $alert)
    {
        $details = $alert->details ?? [];
        $ids = $details['transaction_ids'] ?? (isset($details['transaction_id']) ? [$details['transaction_id']] : []);

        $query = Transaction::where('user_id', $alert->user_id)->orderBy('id');

        if (!empty($ids)) {
            return $query->whereIn('id', $ids)->get();
        }

        return $query->where('currency', 'NGN')
            ->whereBetween('created_at', [$alert->created_at->copy()->subDay(), $alert->created_at])
            ->limit(200)
            ->get();
    }
}