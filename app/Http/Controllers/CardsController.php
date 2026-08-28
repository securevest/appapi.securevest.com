<?php

namespace App\Http\Controllers;

use App\Http\Requests\CardRequests\RequestCardRequest;
use App\Models\CardRequest;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\ActivityLogger;
use App\Services\CardSettingsService;
use App\Services\TransactionHashService;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CardsController extends Controller
{
    use VerifiesPin;

    public function __construct(private CardSettingsService $settings) {}

    public function index(Request $request)
    {
        $requests = CardRequest::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['card_requests' => $requests]);
    }

    public function store(RequestCardRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        $rate = $this->settings->get('usd_ngn_rate', 1650.0);

        $fee = match ($data['card_type']) {
            'virtual' => $data['currency'] === 'NGN'
                ? $this->settings->get('virtual_ngn_fee', 50.0)
                : round($this->settings->get('virtual_usd_fee', 2.0) * $rate, 2),
            'physical' => $this->settings->get('physical_ngn_fee', 100.0),
        };

        if ($user->ngn_balance < $fee) {
            throw ValidationException::withMessages([
                'fee' => ['Insufficient wallet balance.'],
            ]);
        }

        $cardRequest = DB::transaction(function () use ($request, $user, $data, $fee) {
            $lockedUser = \App\Models\User::where('id', $user->id)->lockForUpdate()->first();
            $balanceBefore = $lockedUser->ngn_balance;
            $balanceAfter = $balanceBefore - $fee;
            $lockedUser->forceFill(['ngn_balance' => $balanceAfter])->save();

            $category = TransactionCategory::where('slug', 'cards')->first();
            $txn = Transaction::create([
                'reference' => 'CARD-' . Str::upper(Str::random(12)),
                'user_id' => $lockedUser->id,
                'transaction_category_id' => $category?->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $fee,
                'fee' => 0,
                'total_amount' => $fee,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $lockedUser->usd_balance,
                'usd_balance_after' => $lockedUser->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "{$data['card_type']} card issuance fee ({$data['currency']} {$data['scheme']})",
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            return CardRequest::create([
                'user_id' => $lockedUser->id,
                'card_type' => $data['card_type'],
                'currency' => $data['currency'],
                'scheme' => $data['scheme'],
                'delivery_address' => $data['delivery_address'] ?? null,
                'delivery_city' => $data['delivery_city'] ?? null,
                'delivery_state' => $data['delivery_state'] ?? null,
                'fee' => $fee,
                'transaction_id' => $txn->id,
                'status' => 'pending',
            ]);
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'card_requested',
            description: "{$data['card_type']} card requested ({$data['currency']} {$data['scheme']})",
            request: $request,
            metadata: ['card_request_id' => $cardRequest->id],
        );

        return response()->json([
            'message' => 'Your card request has been submitted.',
            'card_request' => $cardRequest,
            'new_wallet_balance' => $user->fresh()->ngn_balance,
        ], 201);
    }

    public function settings()
    {
        return response()->json([
            'virtual_ngn_fee' => $this->settings->get('virtual_ngn_fee', 50.0),
            'virtual_usd_fee' => $this->settings->get('virtual_usd_fee', 2.0),
            'physical_ngn_fee' => $this->settings->get('physical_ngn_fee', 100.0),
            'usd_ngn_rate' => $this->settings->get('usd_ngn_rate', 1650.0),
        ]);
    }

    public function topUp(Request $request, CardRequest $cardRequest)
    {
        if ($cardRequest->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($cardRequest->status !== 'issued') {
            throw ValidationException::withMessages(['card' => ['This card is not yet active.']]);
        }

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'pin' => ['required', 'digits:4'],
        ]);

        $user = $request->user();
        $this->verifyPin($user, $data['pin']);

        $amount = (float) $data['amount']; // in the card's own currency
        $rate = $this->settings->get('usd_ngn_rate', 1650.0);
        $ngnDebit = $cardRequest->currency === 'USD' ? round($amount * $rate, 2) : $amount;

        if ($user->ngn_balance < $ngnDebit) {
            throw ValidationException::withMessages(['amount' => ['Insufficient wallet balance.']]);
        }

        [$txn, $updatedCard] = DB::transaction(function () use ($user, $cardRequest, $amount, $ngnDebit, $rate, $request) {
            $lockedUser = \App\Models\User::where('id', $user->id)->lockForUpdate()->first();

            if ($lockedUser->ngn_balance < $ngnDebit) {
                throw ValidationException::withMessages(['amount' => ['Insufficient wallet balance.']]);
            }

            $balanceBefore = $lockedUser->ngn_balance;
            $balanceAfter = $balanceBefore - $ngnDebit;
            $lockedUser->forceFill(['ngn_balance' => $balanceAfter])->save();

            $category = TransactionCategory::where('slug', 'cards')->first();
            $narration = $cardRequest->currency === 'USD'
                ? "Card top-up: \${$amount} (rate ₦{$rate}/\$)"
                : "Card top-up: ₦{$amount}";

            $txn = Transaction::create([
                'reference' => 'CARDTOPUP-' . Str::upper(Str::random(12)),
                'user_id' => $lockedUser->id,
                'transaction_category_id' => $category?->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $ngnDebit,
                'fee' => 0,
                'total_amount' => $ngnDebit,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $lockedUser->usd_balance,
                'usd_balance_after' => $lockedUser->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => $narration,
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            $lockedCard = CardRequest::where('id', $cardRequest->id)->lockForUpdate()->first();
            $lockedCard->forceFill(['balance' => $lockedCard->balance + $amount])->save();

            return [$txn, $lockedCard->fresh()];
        });

        ActivityLogger::log(
            userId: $user->id,
            action: 'card_topup',
            description: "Topped up card #{$cardRequest->id} with {$amount} {$cardRequest->currency}",
            request: $request,
            metadata: ['card_request_id' => $cardRequest->id, 'ngn_debit' => $ngnDebit],
        );

        return response()->json([
            'message' => 'Card topped up successfully.',
            'card_request' => $updatedCard,
            'new_wallet_balance' => $user->fresh()->ngn_balance,
        ], 201);
    }

    public function transaction(Request $request, CardRequest $cardRequest)
    {
        if ($cardRequest->user_id !== $request->user()->id) {
            abort(403);
        }

        if (!$cardRequest->transaction_id) {
            return response()->json(['transaction' => null]);
        }

        $transaction = Transaction::find($cardRequest->transaction_id);

        return response()->json(['transaction' => $transaction]);
    }


}
