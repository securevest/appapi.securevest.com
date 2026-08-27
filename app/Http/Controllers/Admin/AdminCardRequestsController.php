<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CardRequest;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\TransactionHashService;
use Illuminate\Support\Str;

class AdminCardRequestsController extends Controller
{

    public function index(Request $request)
    {
        $status = $request->query('status');

        $query = CardRequest::with('user:id,first_name,last_name,email,phone_number')
            ->orderByDesc('created_at');

        if ($status) {
            $query->where('status', $status);
        }

        return response()->json(['card_requests' => $query->paginate(20)]);
    }

    public function show(CardRequest $cardRequest)
    {
        $cardRequest->load('user', 'transaction');
        return response()->json(['card_request' => $cardRequest]);
    }

    public function fulfill(Request $request, CardRequest $cardRequest)
    {
        $admin = $request->user();

        $data = $request->validate([
            'masked_pan' => ['nullable', 'string'],
            'sudo_card_id' => ['nullable', 'string'],
            'admin_notes' => ['nullable', 'string'],
        ]);

        $cardRequest->forceFill([
            'status' => 'issued',
            'masked_pan' => $data['masked_pan'] ?? null,
            'sudo_card_id' => $data['sudo_card_id'] ?? null,
            'admin_notes' => $data['admin_notes'] ?? $cardRequest->admin_notes,
            'fulfilled_by' => $admin->id,
            'fulfilled_at' => now(),
        ])->save();

        ActivityLogger::log(
            userId: $cardRequest->user_id,
            action: 'card_request_fulfilled',
            description: "Admin {$admin->email} fulfilled card request #{$cardRequest->id}",
            metadata: ['card_request_id' => $cardRequest->id],
        );

        return response()->json(['message' => 'Card request marked as issued.', 'card_request' => $cardRequest->fresh()]);
    }
    
    public function reject(Request $request, CardRequest $cardRequest)
{
    $admin = $request->user();

    $data = $request->validate([
        'admin_notes' => ['required', 'string'],
    ]);

    $refunded = false;

    if ($cardRequest->fee > 0 && $cardRequest->transaction_id) {
        DB::transaction(function () use ($cardRequest) {
            $user = \App\Models\User::where('id', $cardRequest->user_id)->lockForUpdate()->first();
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore + $cardRequest->fee;
            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $category = \App\Models\TransactionCategory::where('slug', 'cards')->first();
            $refundTxn = \App\Models\Transaction::create([
                'reference' => 'REFUND-' . \Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $cardRequest->fee,
                'fee' => 0,
                'total_amount' => $cardRequest->fee,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Refund: rejected {$cardRequest->card_type} card request",
            ]);

            app(\App\Services\TransactionHashService::class)->chainAndSave($refundTxn);
        });

        $refunded = true;
    }

    $cardRequest->forceFill([
        'status' => 'rejected',
        'admin_notes' => $data['admin_notes'],
        'fulfilled_by' => $admin->id,
        'fulfilled_at' => now(),
    ])->save();

    ActivityLogger::log(
        userId: $cardRequest->user_id,
        action: 'card_request_rejected',
        description: "Admin {$admin->email} rejected card request #{$cardRequest->id}" . ($refunded ? ' (fee refunded)' : ''),
        metadata: ['card_request_id' => $cardRequest->id],
    );

    return response()->json(['message' => 'Card request rejected.', 'card_request' => $cardRequest->fresh()]);
}


}