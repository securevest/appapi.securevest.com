<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\WalletBusyException;
use App\Http\Controllers\Controller;
use App\Models\CardOperation;
use App\Models\VirtualCard;
use App\Services\Cards\CardMoneyService;
use App\Services\Cards\CardService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cards on the dashboard.
 *
 *   GET  admin/cards/summary
 *   GET  admin/cards/operations?status=&operation=&user_id=
 *   GET  admin/cards/operations/{cardOperation}
 *   POST admin/cards/operations/{cardOperation}/resolve   {outcome, card_id?, notes}   finance + super admin
 *   GET  admin/cards/list?status=&user_id=
 *   POST admin/cards/{virtualCard}/freeze                  {reason}   every role (suspected fraud)
 *   POST admin/cards/{virtualCard}/unfreeze                {reason}   compliance + super admin
 *
 * Every view and action is recorded by admin.audit.
 */
class AdminCardsController extends Controller
{
    private const STATUSES = [
        CardOperation::CHARGING, CardOperation::RESERVED, CardOperation::CHARGED, CardOperation::PENDING,
        CardOperation::COMPLETED, CardOperation::REFUND_PENDING, CardOperation::REVERSED,
        CardOperation::FAILED, CardOperation::REVIEW,
    ];

    public function __construct(
        private CardMoneyService $money,
        private CardService $cards,
    ) {}

    public function summary()
    {
        $byStatus = CardOperation::selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $cards = VirtualCard::selectRaw('status, COUNT(*) as total, SUM(balance) as balance')->groupBy('status')->get()->keyBy('status');

        return response()->json([
            'review' => (int) ($byStatus[CardOperation::REVIEW] ?? 0),
            'refund_pending' => (int) ($byStatus[CardOperation::REFUND_PENDING] ?? 0),
            'waiting_for_bank' => (int) ($byStatus[CardOperation::RESERVED] ?? 0) + (int) ($byStatus[CardOperation::CHARGING] ?? 0),
            'oldest_review_at' => CardOperation::where('status', CardOperation::REVIEW)->min('updated_at'),
            'cards_active' => (int) ($cards[VirtualCard::ACTIVE]->total ?? 0),
            'cards_frozen' => (int) ($cards[VirtualCard::FROZEN]->total ?? 0),
            'balance_on_cards_usd' => round((float) ($cards[VirtualCard::ACTIVE]->balance ?? 0) + (float) ($cards[VirtualCard::FROZEN]->balance ?? 0), 2),
            'enabled' => (bool) config('cards.enabled'),
        ]);
    }

    public function operations(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'operation' => ['nullable', Rule::in([CardOperation::CREATE, CardOperation::FUND, CardOperation::WITHDRAW])],
            'user_id' => ['nullable', 'integer'],
        ]);

        $query = CardOperation::with(['user:id,username,first_name,last_name,email', 'card:id,card_type,masked_pan,status'])
            ->orderByDesc('id');

        foreach (['status', 'operation', 'user_id'] as $field) {
            if (!empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        return response()->json(['operations' => $query->paginate(25)]);
    }

    public function operation(CardOperation $cardOperation)
    {
        $cardOperation->load(['user:id,username,first_name,last_name,email,status', 'card']);
        $cardOperation->makeVisible(['provider_response', 'vfd_reference', 'refund_vfd_reference', 'reviewed_by_admin_id']);

        return response()->json(['operation' => $cardOperation]);
    }

    public function resolve(Request $request, CardOperation $cardOperation)
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['happened', 'did_not_happen'])],
            'card_id' => ['nullable', 'string', 'max:100'],
            'notes' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        try {
            $op = $this->money->resolveReview(
                $cardOperation,
                $data['outcome'] === 'happened',
                $data['card_id'] ?? null,
                $request->user(),
                $data['notes'],
            );
        } catch (WalletBusyException $e) {
            throw ValidationException::withMessages(['outcome' => ['The customer is in the middle of another payment. Try again in a moment.']]);
        }

        return response()->json([
            'message' => match ($op->status) {
                CardOperation::COMPLETED => 'Recorded as completed.',
                CardOperation::REVERSED => 'Recorded as not happened. The customer has been refunded.',
                CardOperation::REFUND_PENDING => 'Recorded as not happened. The Naira refund is being sent back through VFD.',
                CardOperation::FAILED => 'Recorded as not happened. Nothing moved.',
                default => 'Recorded.',
            },
            'operation' => $op,
        ]);
    }

    public function cards(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([VirtualCard::ACTIVE, VirtualCard::FROZEN, VirtualCard::TERMINATED])],
            'user_id' => ['nullable', 'integer'],
        ]);

        $query = VirtualCard::with('user:id,username,first_name,last_name,email')->orderByDesc('id');

        foreach (['status', 'user_id'] as $field) {
            if (!empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        return response()->json(['cards' => $query->paginate(25)]);
    }

    /** Stops a card at the provider for suspected fraud. The customer cannot unfreeze it themselves. */
    public function freeze(Request $request, VirtualCard $virtualCard)
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        $card = $this->cards->freeze($virtualCard, $request, byAdmin: true);

        return response()->json(['message' => 'The card is frozen. The customer cannot unfreeze it.', 'card' => $card]);
    }

    public function unfreeze(Request $request, VirtualCard $virtualCard)
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        $card = $this->cards->unfreeze($virtualCard, $request, byAdmin: true);

        return response()->json(['message' => 'The card is active again.', 'card' => $card]);
    }
}
