<?php

namespace App\Http\Controllers;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customer Service Center.
 *
 *   GET  support/contacts                    email, phone, WhatsApp, hours, categories
 *   GET  support/tickets                     the customer's complaints, newest first
 *   POST support/tickets                     {category, subject, message, transaction_reference?}
 *   GET  support/tickets/{reference}         one complaint with its messages
 *   POST support/tickets/{reference}/reply   {message}
 *   POST support/tickets/{reference}/close   the customer says it is sorted
 */
class SupportController extends Controller
{
    public function contacts()
    {
        return response()->json([
            'email' => config('support.email') ?: null,
            'phone' => config('support.phone') ?: null,
            'whatsapp' => config('support.whatsapp') ?: null,
            'hours' => config('support.hours') ?: null,
            'categories' => collect(config('support.categories'))
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])
                ->values(),
        ]);
    }

    public function index(Request $request)
    {
        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->orderByDesc('updated_at')
            ->paginate(20, ['id', 'reference', 'category', 'subject', 'status', 'last_admin_message_at', 'created_at', 'updated_at']);

        return response()->json(['tickets' => $tickets]);
    }

    public function store(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(config('support.categories')))],
            'subject' => ['required', 'string', 'min:4', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:3000'],
            'transaction_reference' => ['nullable', 'string', 'max:60'],
        ]);

        $open = SupportTicket::where('user_id', $user->id)->whereIn('status', SupportTicket::ACTIVE)->count();

        if ($open >= (int) config('support.max_open_tickets', 5)) {
            throw ValidationException::withMessages([
                'message' => ['You already have several open requests. Please wait for a reply, or add to one of them.'],
            ]);
        }

        $ticket = DB::transaction(function () use ($user, $data) {
            $ticket = SupportTicket::create([
                'reference' => SupportTicket::newReference(),
                'user_id' => $user->id,
                'category' => $data['category'],
                'subject' => trim($data['subject']),
                'transaction_reference' => isset($data['transaction_reference']) ? trim($data['transaction_reference']) : null,
                'status' => SupportTicket::OPEN,
                'last_customer_message_at' => now(),
            ]);

            SupportTicketMessage::create([
                'support_ticket_id' => $ticket->id,
                'author_type' => 'customer',
                'author_id' => $user->id,
                'body' => trim($data['message']),
            ]);

            return $ticket;
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'support_ticket_opened',
            description: "Support request {$ticket->reference}: {$ticket->subject}",
            request: $request,
        );

        return response()->json([
            'message' => "Thank you. Your reference is {$ticket->reference}. We will reply here and by notification.",
            'ticket' => $this->present($ticket->fresh('messages')),
        ], 201);
    }

    public function show(Request $request, string $reference)
    {
        return response()->json(['ticket' => $this->present($this->find($request, $reference)->load('messages'))]);
    }

    public function reply(Request $request, string $reference)
    {
        $ticket = $this->find($request, $reference);
        $data = $request->validate(['message' => ['required', 'string', 'min:2', 'max:3000']]);

        if ($ticket->status === SupportTicket::CLOSED) {
            throw ValidationException::withMessages(['message' => ['This request is closed. Please open a new one.']]);
        }

        DB::transaction(function () use ($ticket, $data, $request) {
            SupportTicketMessage::create([
                'support_ticket_id' => $ticket->id,
                'author_type' => 'customer',
                'author_id' => $request->user()->id,
                'body' => trim($data['message']),
            ]);

            // A reply reopens a resolved request.
            $ticket->forceFill([
                'status' => SupportTicket::OPEN,
                'resolved_at' => null,
                'last_customer_message_at' => now(),
            ])->save();
        });

        return response()->json(['ticket' => $this->present($ticket->fresh('messages'))]);
    }

    public function close(Request $request, string $reference)
    {
        $ticket = $this->find($request, $reference);

        if ($ticket->status !== SupportTicket::CLOSED) {
            $ticket->forceFill(['status' => SupportTicket::CLOSED, 'resolved_at' => $ticket->resolved_at ?? now()])->save();
        }

        return response()->json(['ticket' => $this->present($ticket->fresh('messages'))]);
    }

    private function find(Request $request, string $reference): SupportTicket
    {
        return SupportTicket::where('user_id', $request->user()->id)
            ->where('reference', strtoupper($reference))
            ->firstOrFail();
    }

    /** What the customer sees: never admin ids or emails, only the name support signs with. */
    private function present(SupportTicket $ticket): array
    {
        return [
            'reference' => $ticket->reference,
            'category' => $ticket->category,
            'category_label' => $ticket->category_label,
            'subject' => $ticket->subject,
            'transaction_reference' => $ticket->transaction_reference,
            'status' => $ticket->status,
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
            'messages' => $ticket->relationLoaded('messages')
                ? $ticket->messages->map(fn (SupportTicketMessage $m) => [
                    'id' => $m->id,
                    'from' => $m->author_type,
                    'name' => $m->author_type === 'admin' ? ($m->author_name ?: 'SecureVest Support') : null,
                    'body' => $m->body,
                    'created_at' => $m->created_at?->toIso8601String(),
                ])->values()
                : [],
        ];
    }
}
