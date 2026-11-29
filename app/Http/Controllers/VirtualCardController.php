<?php

namespace App\Http\Controllers;

use App\Exceptions\WalletBusyException;
use App\Models\CardOperation;
use App\Models\VirtualCard;
use App\Services\Cards\CardMoneyService;
use App\Services\Cards\CardService;
use App\Services\PinGuard;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * USD virtual cards.
 *
 *   GET  cards                       cards, fees and what the customer still has to do
 *   POST cards/profile               ID document + selfie + billing address (multipart)
 *   POST cards                       {card_type, amount, pay_with, pin}  create with first funding
 *   POST cards/{card}/fund           {amount, pay_with, pin}
 *   POST cards/{card}/withdraw       {amount, pin}   to the dollar wallet
 *   POST cards/{card}/reveal         {pin}  full number and CVV, live from the provider
 *   GET  cards/{card}/transactions   live from the provider
 *   POST cards/{card}/freeze
 *   POST cards/{card}/unfreeze       {pin}
 *   POST cards/{card}/terminate      {pin}  only when the card is empty
 *
 * Money responses: completed -> 200, processing or being checked -> 202, refunded or refused -> 422.
 */
class VirtualCardController extends Controller
{
    public function __construct(
        private CardService $cards,
        private CardMoneyService $money,
        private PinGuard $pins,
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'enabled' => (bool) config('cards.enabled'),
            'profile_status' => $this->cards->kycStatus($user),
            'pricing' => $this->cards->pricing(),
            'usd_balance' => (float) $user->usd_balance,
            'cards' => $user->virtualCards()
                ->where('status', '!=', VirtualCard::TERMINATED)
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function profile(Request $request)
    {
        $this->cards->ensureEnabled();

        $data = $request->validate([
            'id_type' => ['required', Rule::in(array_keys(config('cards.id_types')))],
            'id_number' => ['required', 'string', 'min:5', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/'],
            'id_expiry' => ['nullable', 'date', 'after:today', Rule::requiredIf(fn () => $request->input('id_type') !== 'NIN')],
            'id_image' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'selfie' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'address' => ['required', 'string', 'min:5', 'max:255'],
            'city' => ['required', 'string', 'min:2', 'max:100'],
            'state' => ['required', 'string', 'min:2', 'max:100'],
            'postal_code' => ['required', 'digits:6'],
        ]);

        $user = $request->user();

        if ((int) $user->tier < 1 || !$user->bvn_verified_at) {
            abort(422, 'Please verify your identity before setting up a card.');
        }

        $this->cards->saveKyc($user, $data, $request->file('id_image'), $request->file('selfie'), $request);

        return response()->json([
            'message' => 'Your card profile documents have been saved.',
            'profile_status' => $this->cards->kycStatus($user->fresh()),
        ]);
    }

    public function create(Request $request)
    {
        $this->cards->ensureEnabled();

        $data = $request->validate([
            'card_type' => ['required', Rule::in(['VISA', 'MASTERCARD'])],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:100000'],
            'pay_with' => ['required', Rule::in(['USD', 'NGN'])],
            'pin' => ['required', 'digits:4'],
        ]);

        $user = $this->verified($request, $data['pin']);

        try {
            $op = $this->money->create($user, $data['card_type'], (float) $data['amount'], $data['pay_with'], $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return $this->respond($op, $user, 'Your card is ready.');
    }

    public function fund(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();
        $card = $this->own($request, $card);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:100000'],
            'pay_with' => ['required', Rule::in(['USD', 'NGN'])],
            'pin' => ['required', 'digits:4'],
        ]);

        $user = $this->verified($request, $data['pin']);

        try {
            $op = $this->money->fund($user, $card, (float) $data['amount'], $data['pay_with'], $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return $this->respond($op, $user, 'Your card has been funded.');
    }

    public function withdraw(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();
        $card = $this->own($request, $card);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:1', 'max:100000'],
            'pin' => ['required', 'digits:4'],
        ]);

        $user = $this->verified($request, $data['pin']);

        try {
            $op = $this->money->withdraw($user, $card, (float) $data['amount'], $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return $this->respond($op, $user, '$' . number_format((float) $op->usd_total, 2) . ' has been added to your dollar balance.');
    }

    public function reveal(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();
        $card = $this->own($request, $card);

        $data = $request->validate(['pin' => ['required', 'digits:4']]);
        $this->pins->check($request->user(), (string) $data['pin'], $request);

        return response()
            ->json(['card' => $this->cards->reveal($card)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function transactions(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();

        return response()->json(['transactions' => $this->cards->transactions($this->own($request, $card))]);
    }

    public function freeze(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();
        $card = $this->cards->freeze($this->own($request, $card), $request);

        return response()->json(['message' => 'Your card is frozen. Payments will be declined until you unfreeze it.', 'card' => $card]);
    }

    public function unfreeze(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();
        $card = $this->own($request, $card);

        $data = $request->validate(['pin' => ['required', 'digits:4']]);
        $this->pins->check($request->user(), (string) $data['pin'], $request);

        return response()->json(['message' => 'Your card is active again.', 'card' => $this->cards->unfreeze($card, $request)]);
    }

    public function terminate(Request $request, VirtualCard $card)
    {
        $this->cards->ensureEnabled();
        $card = $this->own($request, $card);

        $data = $request->validate(['pin' => ['required', 'digits:4']]);
        $this->pins->check($request->user(), (string) $data['pin'], $request);

        $this->cards->terminate($card, $request);

        return response()->json(['message' => 'Your card has been closed.']);
    }

    // ------------------------------------------------------------------

    private function verified(Request $request, string $pin)
    {
        $user = $request->user();

        if ((int) $user->tier < 1) {
            throw ValidationException::withMessages(['card' => ['Please verify your identity first.']]);
        }

        $this->pins->check($user, $pin, $request);

        return $user;
    }

    private function respond(CardOperation $op, $user, string $successMessage)
    {
        $fresh = $user->fresh();

        $body = [
            'operation' => $op->only(['reference', 'operation', 'usd_amount', 'usd_fee', 'usd_total', 'paid_in', 'ngn_amount', 'rate', 'status']),
            'card' => $op->virtual_card_id ? VirtualCard::find($op->virtual_card_id) : null,
            'ngn_balance' => (float) $fresh->ngn_balance,
            'usd_balance' => (float) $fresh->usd_balance,
        ];

        return match ($op->status) {
            CardOperation::COMPLETED => response()->json(['message' => $successMessage, 'status' => 'successful'] + $body),

            CardOperation::REVERSED => response()->json([
                'message' => 'This did not go through, so everything has been returned to your balance.',
                'status' => 'failed',
            ] + $body, 422),

            CardOperation::FAILED => response()->json([
                'message' => 'The withdrawal did not go through. Nothing was taken from your card.',
                'status' => 'failed',
            ] + $body, 422),

            CardOperation::REVIEW => response()->json([
                'message' => 'We are confirming this with the card provider. We will update you shortly.',
                'status' => 'processing',
            ] + $body, 202),

            default => response()->json([
                'message' => 'Your payment is processing. If it does not complete, it will be returned to you automatically.',
                'status' => 'processing',
            ] + $body, 202),
        };
    }

    /** Another customer's card is "not found", never "forbidden". */
    private function own(Request $request, VirtualCard $card): VirtualCard
    {
        abort_unless((int) $card->user_id === (int) $request->user()->id, 404);

        return $card;
    }
}
