<?php

namespace App\Http\Controllers;

use App\Exceptions\WalletBusyException;
use App\Models\CurrencyConversion;
use App\Services\CurrencyConversionService;
use App\Services\PinGuard;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 *   GET  fx/rates     today's rates, limits, balances, and whether conversion is available
 *   POST fx/quote     {direction, amount}        what the customer would get (no PIN)
 *   POST fx/convert   {direction, amount, pin}   converts
 *
 * amount is in the currency converted FROM: Naira for ngn_to_usd, dollars for usd_to_ngn.
 * convert responses: completed -> 200, processing -> 202, reversed -> 422.
 */
class CurrencyConversionController extends Controller
{
    public function __construct(
        private CurrencyConversionService $conversions,
        private PinGuard $pins,
    ) {}

    public function rates(Request $request)
    {
        $user = $request->user();

        return response()->json($this->conversions->rates() + [
            'ngn_balance' => (float) $user->ngn_balance,
            'usd_balance' => (float) $user->usd_balance,
        ]);
    }

    public function quote(Request $request)
    {
        $data = $this->validated($request, withPin: false);

        return response()->json(['quote' => $this->conversions->quote($data['direction'], $data['amount'])]);
    }

    public function convert(Request $request)
    {
        $user = $request->user();
        $data = $this->validated($request, withPin: true);

        if ($user->tier < 1) {
            throw ValidationException::withMessages(['amount' => ['Please verify your identity before converting.']]);
        }

        $this->pins->check($user, (string) $data['pin'], $request);

        try {
            $conversion = $this->conversions->convert($user, $data['direction'], $data['amount'], $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        $fresh = $user->fresh();
        $body = [
            'conversion' => [
                'reference' => $conversion->reference,
                'direction' => $conversion->direction,
                'ngn_amount' => (float) $conversion->ngn_amount,
                'usd_amount' => (float) $conversion->usd_amount,
                'rate' => (float) $conversion->rate,
                'status' => $conversion->status,
            ],
            'ngn_balance' => (float) $fresh->ngn_balance,
            'usd_balance' => (float) $fresh->usd_balance,
        ];

        return match ($conversion->status) {
            CurrencyConversion::COMPLETED => response()->json(['message' => 'Conversion successful.', 'status' => 'successful'] + $body),

            CurrencyConversion::REVERSED => response()->json([
                'message' => 'The conversion did not go through, so nothing was taken from your balance.',
                'status' => 'failed',
            ] + $body, 422),

            default => response()->json([
                'message' => 'Your conversion is processing. We will update you as soon as the bank confirms.',
                'status' => 'processing',
            ] + $body, 202),
        };
    }

    private function validated(Request $request, bool $withPin): array
    {
        return $request->validate([
            'direction' => ['required', Rule::in([CurrencyConversion::NGN_TO_USD, CurrencyConversion::USD_TO_NGN])],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000'],
        ] + ($withPin ? ['pin' => ['required', 'digits:4']] : []));
    }
}
