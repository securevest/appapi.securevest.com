<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CardRequest;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\TransactionHashService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminCardRequestsController extends Controller
{
    /**
     * Only requests in these statuses can still be fulfilled or rejected.
     * Anything already issued or rejected is final.
     */
    private const OPEN_STATUSES = ['pending', 'processing'];

    public function __construct(private TransactionHashService $hashService) {}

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
            'masked_pan' => ['nullable', 'string', 'max:30'],
            'sudo_card_id' => ['nullable', 'string', 'max:100'],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = DB::transaction(function () use ($cardRequest, $data, $admin) {
            // Lock the row so two admins clicking at once can't both act on it.
            $locked = CardRequest::whereKey($cardRequest->id)->lockForUpdate()->firstOrFail();

            $this->assertOpen($locked);

            $locked->forceFill([
                'status' => 'issued',
                'masked_pan' => $data['masked_pan'] ?? null,
                'sudo_card_id' => $data['sudo_card_id'] ?? null,
                'admin_notes' => $data['admin_notes'] ?? $locked->admin_notes,
                'fulfilled_by' => $admin->id,
                'fulfilled_at' => now(),
            ])->save();

            return $locked;
        });

        ActivityLogger::log(
            userId: $updated->user_id,
            action: 'card_request_fulfilled',
            description: "Admin {$admin->email} fulfilled card request #{$updated->id}",
            request: $request,
            metadata: ['card_request_id' => $updated->id, 'admin_id' => $admin->id],
            subject: $updated,
        );

        return response()->json([
            'message' => 'Card request marked as issued.',
            'card_request' => $updated->fresh(),
        ]);
    }

    public function reject(Request $request, CardRequest $cardRequest)
    {
        $admin = $request->user();

        $data = $request->validate([
            'admin_notes' => ['required', 'string', 'max:1000'],
        ]);

        $refunded = false;

        $updated = DB::transaction(function () use ($cardRequest, $data, $admin, &$refunded) {
            // Lock first, then check status, so a second reject (double click,
            // retry, or another admin) sees "rejected" and stops before any refund.
            $locked = CardRequest::whereKey($cardRequest->id)->lockForUpdate()->firstOrFail();

            $this->assertOpen($locked);

            if ($locked->fee > 0 && $locked->transaction_id) {
                $user = User::whereKey($locked->user_id)->lockForUpdate()->firstOrFail();

                $balanceBefore = (string) $user->ngn_balance;
                $balanceAfter = bcadd($balanceBefore, (string) $locked->fee, 2);

                $user->forceFill(['ngn_balance' => $balanceAfter])->save();

                $category = TransactionCategory::where('slug', 'cards')->first();

                $refundTxn = Transaction::create([
                    'reference' => 'REFUND-' . Str::upper(Str::random(12)),
                    'user_id' => $user->id,
                    'transaction_category_id' => $category?->id,
                    'type' => 'credit',
                    'channel' => 'app',
                    'currency' => 'NGN',
                    'amount' => $locked->fee,
                    'fee' => 0,
                    'total_amount' => $locked->fee,
                    'ngn_balance_before' => $balanceBefore,
                    'ngn_balance_after' => $balanceAfter,
                    'usd_balance_before' => $user->usd_balance,
                    'usd_balance_after' => $user->usd_balance,
                    'status' => 'successful',
                    'initiated_at' => now(),
                    'completed_at' => now(),
                    'provider' => 'internal_wallet_transfer',
                    'narration' => "Refund: rejected {$locked->card_type} card request",
                ]);

                $this->hashService->chainAndSave($refundTxn);

                $refunded = true;
            }

            $locked->forceFill([
                'status' => 'rejected',
                'admin_notes' => $data['admin_notes'],
                'fulfilled_by' => $admin->id,
                'fulfilled_at' => now(),
            ])->save();

            return $locked;
        });

        ActivityLogger::log(
            userId: $updated->user_id,
            action: 'card_request_rejected',
            description: "Admin {$admin->email} rejected card request #{$updated->id}" . ($refunded ? ' (fee refunded)' : ''),
            request: $request,
            metadata: ['card_request_id' => $updated->id, 'admin_id' => $admin->id, 'refunded' => $refunded],
            subject: $updated,
        );

        return response()->json([
            'message' => 'Card request rejected.',
            'card_request' => $updated->fresh(),
        ]);
    }

    private function assertOpen(CardRequest $cardRequest): void
    {
        if (!in_array($cardRequest->status, self::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ["This card request is already {$cardRequest->status} and cannot be changed."],
            ]);
        }
    }
}