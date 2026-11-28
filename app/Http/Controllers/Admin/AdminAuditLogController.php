<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use Illuminate\Http\Request;

class AdminAuditLogController extends Controller
{
    /**
     * GET /api/admin/audit-logs
     *   ?admin_id=   only one admin's actions
     *   ?action=     text match on the action, e.g. "suspend" or "card-requests"
     *   ?target_id=  actions on one record (use with target_type)
     *   ?target_type=App\Models\User
     *   ?from=2026-11-01&to=2026-11-30
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'admin_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:100'],
            'target_type' => ['nullable', 'string', 'max:100'],
            'target_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $query = AdminAuditLog::with('admin:id,name,email,role')->orderByDesc('id');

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

        return response()->json(['audit_logs' => $query->paginate(50)]);
    }
}