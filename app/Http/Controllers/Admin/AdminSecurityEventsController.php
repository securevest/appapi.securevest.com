<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

class AdminSecurityEventsController extends Controller
{
    public function index(Request $request)
    {
        $query = SecurityEvent::with('user:id,username,email', 'device:id,device_model,platform')
            ->orderByDesc('created_at');

        if ($request->filled('reviewed')) {
            $query->where('reviewed', $request->boolean('reviewed'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        return response()->json(['security_events' => $query->paginate(20)]);
    }

    public function markReviewed(Request $request, SecurityEvent $securityEvent)
    {
        $admin = $request->user();

        $securityEvent->forceFill([
            'reviewed' => true,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ])->save();

        ActivityLogger::log(
            userId: $securityEvent->user_id,
            action: 'security_event_reviewed',
            description: "Admin {$admin->email} marked security event #{$securityEvent->id} as reviewed",
            request: $request,
        );

        return response()->json(['message' => 'Marked as reviewed.', 'security_event' => $securityEvent->fresh()]);
    }
}