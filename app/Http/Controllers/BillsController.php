<?php

namespace App\Http\Controllers;

use App\Http\Requests\Bills\PayBillRequest;
use App\Models\BillPayment;
use App\Models\BillPlan;
use App\Models\BillProvider;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\DataStationService;
use App\Services\TransactionHashService;
use App\Traits\VerifiesPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BillsController extends Controller
{

    use VerifiesPin;

    public function catalog()
    {
        $providers = BillProvider::with('plans')
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('category');

        return response()->json(['catalog' => $providers]);
    }

    public function pay(PayBillRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        $this->verifyPin($user, $data['pin']);

        $amount = (float) $data['amount'];

        [$txn, $billPayment] = DB::transaction(function () use ($request, $user, $data, $amount) {
            $lockedUser = \App\Models\User::where('id', $user->id)->lockForUpdate()->first();

            if ($lockedUser->ngn_balance < $amount) {
                throw ValidationException::withMessages([
                    'amount' => ['Insufficient wallet balance.'],
                ]);
            }

            $balanceBefore = $lockedUser->ngn_balance;
            $balanceAfter = $balanceBefore - $amount;
            $lockedUser->forceFill(['ngn_balance' => $balanceAfter])->save();

            $category = TransactionCategory::where('slug', $data['type'])->first()
                ?? TransactionCategory::where('slug', 'bills')->first();

            $txn = Transaction::create([
                'reference' => 'BILL-' . Str::upper(Str::random(12)),
                'user_id' => $lockedUser->id,
                'transaction_category_id' => $category?->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $lockedUser->usd_balance,
                'usd_balance_after' => $lockedUser->usd_balance,
                'status' => 'successful', // the wallet debit itself is final
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'datastation',
                'narration' => $this->buildNarration($data),
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            $billPayment = BillPayment::create([
                'user_id' => $lockedUser->id,
                'transaction_id' => $txn->id,
                'type' => $data['type'],
                'provider' => $data['provider'],
                'recipient' => $data['recipient'],
                'plan_name' => $data['plan_name'] ?? null,
                'meter_type' => $data['meter_type'] ?? null,
                'amount' => $amount,
                'status' => 'pending', // the actual delivery is still unconfirmed
            ]);

            return [$txn, $billPayment];
        });

        // Now attempt the actual DataStation call, outside the DB transaction
        // (an external HTTP call has no place inside a DB lock/transaction —
        // it would hold the row lock open for the full network round trip).
        $provider = BillProvider::where('code', $data['provider'])->firstOrFail();
        $ref = $provider->external_reference ?? [];
        $dataStation = app(DataStationService::class);

        try {
            $providerResult = match ($data['type']) {
                'airtime' => $dataStation->buyAirtime($ref['network_id'], $data['recipient'], $amount),
                'data' => $this->purchaseData($dataStation, $provider, $ref, $data),
                'electricity' => $dataStation->payElectricity($ref['disco_name'], $amount, $data['recipient'], $data['meter_type'] === 'prepaid' ? 1 : 2),
                'cable' => $this->purchaseCable($dataStation, $provider, $ref, $data),
                default => ['success' => false, 'message' => 'Unsupported bill type.'],
            };
        } catch (\Throwable $e) {
            // Network error, timeout, or anything unexpected — genuinely
            // ambiguous. Leave status as 'pending' for the reconciliation
            // job to resolve later; do NOT refund here, since it may have
            // actually succeeded on DataStation's end.
            report($e);

            return response()->json([
                'message' => 'Your payment is processing. You will be notified once it completes.',
                'bill_payment' => $billPayment->fresh(),
                'new_wallet_balance' => $user->fresh()->ngn_balance,
            ], 202);
        }

        if ($providerResult['success']) {
            $billPayment->forceFill([
                'status' => 'successful',
                'provider_reference' => $providerResult['reference'] ?? null,
                'provider_response' => $providerResult['raw'],
            ])->save();

            if (in_array($data['type'], ['airtime', 'data']) && ($data['save_beneficiary'] ?? false)) {
                \App\Models\BillBeneficiary::updateOrCreate(
                    ['user_id' => $user->id, 'type' => $data['type'], 'recipient' => $data['recipient']],
                    ['provider' => $data['provider'], 'last_used_at' => now()]
                );

                \App\Models\BillBeneficiary::where('user_id', $user->id)
                ->where('type', $data['type'])
                ->where('recipient', $data['recipient'])
                ->update(['last_used_at' => now()]);
            }

            ActivityLogger::log(
                userId: $user->id,
                action: 'bill_payment',
                description: "Paid ₦{$amount} for {$data['type']} ({$data['provider']}) via DataStation",
                request: $request,
                metadata: ['bill_payment_id' => $billPayment->id],
            );

            return response()->json([
                'message' => $providerResult['message'] ?? 'Payment successful.',
                'bill_payment' => $billPayment->fresh(),
                'new_wallet_balance' => $user->fresh()->ngn_balance,
            ], 201);
        }

        // Clean, confirmed failure from DataStation (not ambiguous) — safe
        // to refund immediately, since we know for certain nothing was delivered.
        DB::transaction(function () use ($user, $amount, $billPayment, $providerResult) {
            $lockedUser = \App\Models\User::where('id', $user->id)->lockForUpdate()->first();
            $balanceBefore = $lockedUser->ngn_balance;
            $balanceAfter = $balanceBefore + $amount;
            $lockedUser->forceFill(['ngn_balance' => $balanceAfter])->save();

            $billPayment->forceFill([
                'status' => 'failed',
                'provider_response' => $providerResult['raw'] ?? null,
            ])->save();

            $category = TransactionCategory::where('slug', 'bills')->first();
            $refundTxn = Transaction::create([
                'reference' => 'REFUND-' . Str::upper(Str::random(12)),
                'user_id' => $lockedUser->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $lockedUser->usd_balance,
                'usd_balance_after' => $lockedUser->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => 'Refund: failed bill payment',
            ]);

            app(TransactionHashService::class)->chainAndSave($refundTxn);
        });

        throw ValidationException::withMessages([
            'provider' => [$providerResult['message'] ?? 'The transaction could not be completed. Your wallet has been refunded.'],
        ]);
    }

    private function purchaseData(DataStationService $dataStation, BillProvider $provider, array $ref, array $data): array
    {
        $plan = BillPlan::where('bill_provider_id', $provider->id)
            ->where('name', $data['plan_name'])
            ->first();

        if (!$plan || !isset($plan->external_reference['plan_id'])) {
            return ['success' => false, 'message' => 'Selected data plan is no longer available.'];
        }

        return $dataStation->buyData($ref['network_id'], $data['recipient'], $plan->external_reference['plan_id']);
    }

    private function purchaseCable(DataStationService $dataStation, BillProvider $provider, array $ref, array $data): array
    {
        $plan = BillPlan::where('bill_provider_id', $provider->id)
            ->where('name', $data['plan_name'])
            ->first();

        if (!$plan || !isset($plan->external_reference['cableplan_id'])) {
            return ['success' => false, 'message' => 'Selected cable package is no longer available.'];
        }

        return $dataStation->buyCable($ref['cablename_id'], $plan->external_reference['cableplan_id'], $data['recipient']);
    }

    private function buildNarration(array $data): string
    {
        return match ($data['type']) {
            'airtime' => "Airtime top-up ({$data['provider']}) — {$data['recipient']}",
            'data' => "Data purchase ({$data['provider']} - {$data['plan_name']}) — {$data['recipient']}",
            'electricity' => "Electricity payment ({$data['provider']}) — {$data['recipient']}",
            'cable' => "Cable TV renewal ({$data['provider']} - {$data['plan_name']}) — {$data['recipient']}",
            default => 'Bill payment',
        };
    }

    public function validateMeter(Request $request)
    {

        $data = $request->validate([
            'meter_number' => ['required', 'string'],
            'disco' => ['required', 'string'], // bill_provider code
            'meter_type' => ['required', 'in:prepaid,postpaid'],
        ]);

        $provider = BillProvider::where('code', $data['disco'])->firstOrFail();
        $discoName = $provider->external_reference['disco_name'] ?? $provider->name;

        $result = app(DataStationService::class)->validateMeter(
            $data['meter_number'],
            $discoName,
            $data['meter_type'] === 'prepaid' ? 1 : 2
        );

        if (!$result['success']) {
            throw ValidationException::withMessages([
                'meter_number' => [$result['message'] ?? 'Invalid meter number.'],
            ]);
        }

        return response()->json([
            'customer_name' => $result['customer_name'],
            'customer_address' => $result['customer_address'],
        ]);
    }

    public function validateIuc(Request $request)
    {
        
        $data = $request->validate([
            'smart_card_number' => ['required', 'string'],
            'provider' => ['required', 'string'],
        ]);

        $provider = BillProvider::where('code', $data['provider'])->firstOrFail();

        $result = app(DataStationService::class)->validateIuc($data['smart_card_number'], $provider->name);

        if (!$result['success']) {
            throw ValidationException::withMessages([
                'smart_card_number' => [$result['message'] ?? 'Invalid smart card / IUC number.'],
            ]);
        }

        return response()->json(['customer_name' => $result['customer_name']]);
    }


    public function beneficiaries(Request $request)
    {
        $type = $request->query('type'); // 'airtime' or 'data'

        $query = \App\Models\BillBeneficiary::where('user_id', $request->user()->id);

        if ($type) {
            $query->where('type', $type);
        }

        $beneficiaries = $query->orderByDesc('last_used_at')->limit(5)->get();

        return response()->json(['beneficiaries' => $beneficiaries]);
    }



}