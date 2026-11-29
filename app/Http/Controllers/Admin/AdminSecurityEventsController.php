<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 *   GET  admin/security-events?reviewed=&who=customers|admins&type=&user_id=&from=&to=
 *   POST admin/security-events/{securityEvent}/reviewed   {notes}
 * Compliance and super admin only.
 */
class AdminSecurityEventsController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'who' => ['nullable', 'in:customers,admins'],
            'type' => ['nullable', 'string', 'max:100'],
            'user_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $query = SecurityEvent::with([
            'user:id,username,email,first_name,last_name',
            'admin:id,name,email,role',
            'device:id,device_model,platform',
            'reviewedBy:id,name,email',
        ])->orderByDesc('id');

        if ($request->filled('reviewed')) {
            $query->where('reviewed', $request->boolean('reviewed'));
        }

        if (($data['who'] ?? null) === 'customers') {
            $query->whereNotNull('user_id');
        } elseif (($data['who'] ?? null) === 'admins') {
            $query->whereNotNull('admin_id');
        }

        if (!empty($data['type'])) {
            $query->where('type', $data['type']);
        }

        if (!empty($data['user_id'])) {
            $query->where('user_id', $data['user_id']);
        }

        if (!empty($data['from'])) {
            $query->whereDate('created_at', '>=', $data['from']);
        }

        if (!empty($data['to'])) {
            $query->whereDate('created_at', '<=', $data['to']);
        }

        return response()->json([
            'security_events' => $query->paginate(25),
            'summary' => [
                'unreviewed' => SecurityEvent::where('reviewed', false)->count(),
                'unreviewed_admin' => SecurityEvent::where('reviewed', false)->whereNotNull('admin_id')->count(),
                'last_7_days' => SecurityEvent::where('created_at', '>=', now()->subDays(7))->count(),
                'unreviewed_by_type' => SecurityEvent::where('reviewed', false)
                    ->selectRaw('type, COUNT(*) as total')
                    ->groupBy('type')
                    ->pluck('total', 'type'),
            ],
            'types' => SecurityEvent::query()->distinct()->orderBy('type')->pluck('type'),
        ]);
    }

    public function markReviewed(Request $request, SecurityEvent $securityEvent)
    {
        $data = $request->validate([
            'notes' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $admin = $request->user();

        $event = DB::transaction(function () use ($securityEvent, $admin, $data) {
            $locked = SecurityEvent::whereKey($securityEvent->id)->lockForUpdate()->firstOrFail();

            if ($locked->reviewed) {
                throw ValidationException::withMessages(['notes' => ['This event has already been reviewed.']]);
            }

            // Nobody reviews an event about their own admin account.
            if ($locked->admin_id !== null && (int) $locked->admin_id === (int) $admin->id) {
                throw ValidationException::withMessages(['notes' => ['Another admin must review events about your own account.']]);
            }

            $locked->forceFill([
                'reviewed' => true,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_notes' => trim($data['notes']),
            ])->save();

            return $locked;
        });

        ActivityLogger::log(
            userId: $event->user_id,
            action: 'security_event_reviewed',
            description: "Admin {$admin->email} reviewed security event #{$event->id}",
            request: $request,
            metadata: ['security_event_id' => $event->id, 'admin_id' => $admin->id],
        );

        return response()->json([
            'message' => 'Marked as reviewed.',
            'security_event' => $event->fresh(['reviewedBy:id,name,email']),
        ]);
    }
}
