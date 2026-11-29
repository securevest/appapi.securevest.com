<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Support\Csv;
use Illuminate\Http\Request;

class AdminAuditLogController extends Controller
{
    /**
     * GET /api/admin/audit-logs
     *   ?admin_id=   only one admin's actions
     *   ?action=     text match on the action, e.g. "suspend" or "admin_login"
     *   ?target_type=App\Models\User&target_id=2
     *   ?from=2026-11-01&to=2026-11-30
     */
    public function index(Request $request)
    {
        $logs = $this->filtered($request)
            ->with('admin:id,name,email,role')
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json(['audit_logs' => $logs]);
    }

    /**
     * GET /api/admin/audit-logs/export  (same filters as the list)
     */
    public function export(Request $request)
    {
        $query = $this->filtered($request)->orderBy('id');
        $filename = 'securevest-admin-audit-log-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM for Excel

            fputcsv($out, [
                'ID', 'Time', 'Admin ID', 'Admin email', 'Admin role', 'Action',
                'Target type', 'Target ID', 'Result code', 'IP address', 'Browser', 'Details',
            ]);

            $query->chunk(1000, function ($logs) use ($out) {
                foreach ($logs as $log) {
                    fputcsv($out, Csv::row([
                        $log->id,
                        $log->created_at,
                        $log->admin_id,
                        $log->admin_email,
                        $log->admin_role,
                        $log->action,
                        $log->target_type,
                        $log->target_id,
                        $log->status_code,
                        $log->ip_address,
                        $log->user_agent,
                        $log->metadata,
                    ]));
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filtered(Request $request)
    {
        $data = $request->validate([
            'admin_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:100'],
            'target_type' => ['nullable', 'string', 'max:100'],
            'target_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $query = AdminAuditLog::query();

        if (!empty($data['admin_id'])) {
            $query->where('admin_id', $data['admin_id']);
        }

        if (!empty($data['action'])) {
            $query->where('action', 'like', '%' . $data['action'] . '%');
        }

        if (!empty($data['target_type'])) {
            $query->where('target_type', $data['target_type']);
        }

        if (!empty($data['target_id'])) {
            $query->where('target_id', $data['target_id']);
        }

        if (!empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }

        if (!empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }

        return $query;
    }
}