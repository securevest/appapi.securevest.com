<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Services\CustomerNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Customer complaints, answered by support (and super admin; compliance can read).
 *
 *   GET  admin/support-tickets?status=&category=&search=
 *   GET  admin/support-tickets/summary
 *   GET  admin/support-tickets/{ticket}
 *   POST admin/support-tickets/{ticket}/reply    {message, resolve?}
 *   POST admin/support-tickets/{ticket}/status   {status: open|resolved|closed}
 *   POST admin/support-tickets/{ticket}/assign   assign to me
 */
class AdminSupportTicketsController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:open,answered,resolved,closed,active'],
            'category' => ['nullable', 'string', 'max:30'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $status = $data['status'] ?? 'active';
        $search = trim((string) ($data['search'] ?? ''));

        $tickets = SupportTicket::with(['user:id,username,first_name,last_name,email,phone_number', 'assignedAdmin:id,name'])
            ->when($status === 'active', fn ($q) => $q->whereIn('status', SupportTicket::ACTIVE), fn ($q) => $q->where('status', $status))
            ->when($data['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
                $q->where(fn ($w) => $w
                    ->where('reference', 'like', $like)
                    ->orWhere('subject', 'like', $like)
                    ->orWhere('transaction_reference', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('email', 'like', $like)->orWhere('username', 'like', $like)));
            })
            // Waiting for support longest first.
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderBy('last_customer_message_at')
            ->paginate(25);

        return response()->json(['tickets' => $tickets]);
    }

    public function summary()
    {
        $oldest = SupportTicket::where('status', SupportTicket::OPEN)->min('last_customer_message_at');

        return response()->json([
            'waiting' => SupportTicket::where('status', SupportTicket::OPEN)->count(),
            'answered' => SupportTicket::where('status', SupportTicket::ANSWERED)->count(),
            'oldest_waiting_at' => $oldest ? \Illuminate\Support\Carbon::parse($oldest)->toIso8601String() : null,
            'resolved_today' => SupportTicket::whereIn('status', [SupportTicket::RESOLVED, SupportTicket::CLOSED])
                ->where('resolved_at', '>=', now()->startOfDay())->count(),
        ]);
    }

    public function show(SupportTicket $ticket)
    {
        return response()->json([
            'ticket' => $ticket->load(['messages', 'user:id,username,first_name,last_name,email,phone_number,tier', 'assignedAdmin:id,name']),
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:3000'],
            'resolve' => ['nullable', 'boolean'],
        ]);

        $admin = $request->user();
        $resolve = (bool) ($data['resolve'] ?? false);

        DB::transaction(function () use ($ticket, $data, $admin, $resolve) {
            SupportTicketMessage::create([
                'support_ticket_id' => $ticket->id,
                'author_type' => 'admin',
                'author_id' => $admin->id,
                'author_name' => trim(explode(' ', (string) $admin->name)[0]) . ' (SecureVest Support)',
                'body' => trim($data['message']),
            ]);

            $ticket->forceFill([
                'status' => $resolve ? SupportTicket::RESOLVED : SupportTicket::ANSWERED,
                'resolved_at' => $resolve ? now() : null,
                'assigned_admin_id' => $ticket->assigned_admin_id ?? $admin->id,
                'last_admin_message_at' => now(),
            ])->save();
        });

        CustomerNotifier::send($ticket->user_id, 'account', $resolve ? 'Your request is resolved' : 'Support replied',
            "{$ticket->reference}: {$ticket->subject}", ['support_reference' => $ticket->reference]);

        return response()->json(['message' => $resolve ? 'Reply sent and marked resolved.' : 'Reply sent.', 'ticket' => $ticket->fresh(['messages', 'assignedAdmin:id,name'])]);
    }

    public function status(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate(['status' => ['required', Rule::in([SupportTicket::OPEN, SupportTicket::RESOLVED, SupportTicket::CLOSED])]]);

        $ticket->forceFill([
            'status' => $data['status'],
            'resolved_at' => $data['status'] === SupportTicket::OPEN ? null : ($ticket->resolved_at ?? now()),
        ])->save();

        return response()->json(['message' => 'Status updated.', 'ticket' => $ticket->fresh()]);
    }

    public function assign(Request $request, SupportTicket $ticket)
    {
        $ticket->forceFill(['assigned_admin_id' => $request->user()->id])->save();

        return response()->json(['message' => 'Assigned to you.', 'ticket' => $ticket->fresh('assignedAdmin:id,name')]);
    }
}
