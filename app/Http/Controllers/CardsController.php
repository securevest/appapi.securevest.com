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

        $fee = match ($data['card_type']) {
            'virtual' => $data['currency'] === 'NGN'
                ? $this->settings->get('virtual_ngn_fee', 50.0)
                : $this->settings->get('virtual_usd_fee', 2.0),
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
        ]);
    }

}
