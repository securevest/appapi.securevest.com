<?php

namespace App\Http\Controllers;

use App\Exceptions\WalletBusyException;
use App\Http\Requests\Bills\PayBillRequest;
use App\Models\BillBeneficiary;
use App\Models\BillPayment;
use App\Models\BillProvider;
use App\Services\Bills\BillPaymentService;
use App\Services\Bills\BillProviderClient;
use App\Services\Bills\DataPlanService;
use App\Services\PinGuard;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Airtime, data, electricity and cable TV.
 *
 *   GET  bills/catalog                 providers by type; cable packages with their prices
 *   GET  bills/data-plans?network=MTN  data plans, grouped (Daily, Weekly, Monthly ...)
 *   POST bills/validate-meter          {meter_number, disco, meter_type}
 *   POST bills/validate-iuc            {smart_card_number, provider}
 *   POST bills/pay                     see PayBillRequest
 *   GET  bills/beneficiaries?type=
 *
 * bills/pay: delivered -> 201, processing or being checked -> 202, refunded -> 422.
 */
class BillsController extends Controller
{
    public function __construct(
        private BillPaymentService $bills,
        private BillProviderClient $client,
        private DataPlanService $dataPlans,
        private PinGuard $pins,
    ) {}

    public function catalog()
    {
        $providers = BillProvider::with('plans')
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (BillProvider $p) => [
                'id' => $p->id,
                'category' => $p->category,
                'name' => $p->name,
                'code' => $p->code,
                'logo_url' => $p->logo_url,
                'meta' => $p->meta,
                // Only cable packages come from here; data plans come from bills/data-plans.
                'plans' => $p->category === 'cable'
                    ? $p->plans->map(fn ($plan) => [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'validity' => $plan->validity,
                        'price' => (float) $plan->price,
                    ])->values()
                    : [],
            ])
            ->groupBy('category');

        return response()->json([
            'catalog' => $providers,
            'limits' => config('bills.limits'),
        ]);
    }

    public function dataPlans(Request $request)
    {
        $data = $request->validate(['network' => ['nullable', 'string', 'max:20']]);

        $plans = $this->dataPlans->grouped($data['network'] ?? null);

        if ($plans === []) {
            return response()->json(['message' => 'Data plans are unavailable right now. Please try again shortly.', 'plans' => []], 503);
        }

        return response()->json(['plans' => $plans]);
    }

    public function validateMeter(Request $request)
    {
        $data = $request->validate([
            'meter_number' => ['required', 'string', 'regex:/^\d{6,20}$/'],
            'disco' => ['required', 'string', 'max:50'], // bill_provider code
            'meter_type' => ['required', 'in:prepaid,postpaid'],
        ]);

        $provider = $this->activeProvider('electricity', $data['disco']);
        $result = $this->client->validateMeter($data['meter_number'], (string) ($provider->external_reference['disco_name'] ?? $provider->code), $data['meter_type']);

        if (!$result['valid']) {
            throw ValidationException::withMessages(['meter_number' => [$result['message']]]);
        }

        return response()->json([
            'customer_name' => $result['name'],
            'customer_address' => $result['address'],
        ]);
    }

    public function validateIuc(Request $request)
    {
        $data = $request->validate([
            'smart_card_number' => ['required', 'string', 'regex:/^\d{6,20}$/'],
            'provider' => ['required', 'string', 'max:50'],
        ]);

        $provider = $this->activeProvider('cable', $data['provider']);
        $ext = (array) $provider->external_reference;
        $result = $this->client->validateSmartCard($data['smart_card_number'], (string) ($ext['cablename'] ?? $ext['cablename_id'] ?? $provider->code));

        if (!$result['valid']) {
            throw ValidationException::withMessages(['smart_card_number' => [$result['message']]]);
        }

        return response()->json(['customer_name' => $result['name']]);
    }

    public function pay(PayBillRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->pins->check($user, $data['pin'], $request);

        try {
            // The app sends Idempotency-Key (as for transfers); X-Idempotency-Key also works.
            $key = $request->header('Idempotency-Key') ?: $request->header('X-Idempotency-Key');
            $bill = $this->bills->pay($user, $data, $key ? mb_substr((string) $key, 0, 100) : null, $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        $body = [
            'bill_payment' => $this->publicBill($bill),
            'new_wallet_balance' => (float) $user->fresh()->ngn_balance,
        ];

        return match ($bill->status) {
            BillPayment::COMPLETED => response()->json(['message' => $this->successMessage($bill), 'status' => 'successful'] + $body, 201),

            BillPayment::REVERSED => response()->json([
                'message' => 'This did not go through, so your money has been returned to your wallet.',
                'status' => 'failed',
            ] + $body, 422),

            BillPayment::REVIEW => response()->json([
                'message' => 'We are confirming this with the provider. We will update you shortly.',
                'status' => 'processing',
            ] + $body, 202),

            default => response()->json([
                'message' => 'Your payment is processing. If it does not complete, your money will be returned automatically.',
                'status' => 'processing',
            ] + $body, 202),
        };
    }

    public function beneficiaries(Request $request)
    {
        $data = $request->validate(['type' => ['nullable', 'in:airtime,data']]);

        $beneficiaries = BillBeneficiary::where('user_id', $request->user()->id)
            ->when($data['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->orderByDesc('last_used_at')
            ->limit(5)
            ->get();

        return response()->json(['beneficiaries' => $beneficiaries]);
    }

    private function activeProvider(string $category, string $code): BillProvider
    {
        $provider = BillProvider::where('category', $category)->where('code', $code)->where('is_active', true)->first();

        if (!$provider) {
            throw ValidationException::withMessages(['provider' => ['This provider is not available right now.']]);
        }

        return $provider;
    }

    private function publicBill(BillPayment $bill): array
    {
        return $bill->only([
            'reference', 'type', 'provider', 'recipient', 'customer_name', 'plan_name',
            'meter_type', 'amount', 'status', 'token', 'created_at', 'completed_at',
        ]);
    }

    private function successMessage(BillPayment $bill): string
    {
        return match ($bill->type) {
            'airtime' => 'Airtime sent successfully.',
            'data' => 'Data sent successfully.',
            'electricity' => $bill->token ? "Electricity token: {$bill->token}" : 'Electricity paid successfully.',
            'cable' => 'Your subscription has been renewed.',
            default => 'Payment successful.',
        };
    }
}
