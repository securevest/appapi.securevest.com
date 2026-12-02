<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\WalletBusyException;
use App\Http\Controllers\Controller;
use App\Models\BillPayment;
use App\Services\Bills\BillPaymentService;
use App\Support\TestAccounts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Finance and super admin.
 *
 *   GET  admin/bill-payments?status=&type=&search=
 *   GET  admin/bill-payments/summary
 *   GET  admin/bill-payments/{bill}
 *   POST admin/bill-payments/{bill}/resolve   {happened, notes, token?}
 *        Only for 'review' bills, after checking the provider's dashboard.
 */
class AdminBillPaymentsController extends Controller
{
    public function __construct(private BillPaymentService $bills) {}

    public function summary()
    {
        $today = now()->startOfDay();

        $completedToday = BillPayment::whereNotIn('user_id', TestAccounts::ids())->where('status', BillPayment::COMPLETED)->where('completed_at', '>=', $today);

        return response()->json([
            'today' => [
                'count' => (clone $completedToday)->count(),
                'amount' => (float) (clone $completedToday)->sum('amount'),
                'profit' => (float) (clone $completedToday)->sum('profit'),
            ],
            'needs_review' => [
                'count' => BillPayment::whereNotIn('user_id', TestAccounts::ids())->where('status', BillPayment::REVIEW)->count(),
                'amount' => (float) BillPayment::whereNotIn('user_id', TestAccounts::ids())->where('status', BillPayment::REVIEW)->sum('amount'),
            ],
            'waiting_for_bank' => [
                'count' => BillPayment::whereNotIn('user_id', TestAccounts::ids())->whereIn('status', [BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::REFUND_PENDING])->count(),
                'amount' => (float) BillPayment::whereNotIn('user_id', TestAccounts::ids())->whereIn('status', [BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::REFUND_PENDING])->sum('amount'),
            ],
        ]);
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([
                BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::CHARGED, BillPayment::COMPLETED,
                BillPayment::REFUND_PENDING, BillPayment::REVERSED, BillPayment::REVIEW,
            ])],
            'type' => ['nullable', Rule::in(BillPayment::TYPES)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $bills = BillPayment::with('user:id,username,first_name,last_name,email')
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($data['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($data['search'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('reference', 'like', "%{$v}%")
                ->orWhere('recipient', 'like', "%{$v}%")))
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json(['bill_payments' => $bills]);
    }

    public function show(BillPayment $bill)
    {
        $bill->load(['user:id,username,first_name,last_name,email,phone_number', 'reviewedBy:id,name,email', 'billProvider:id,name,category,code']);

        return response()->json([
            'bill_payment' => $bill->makeVisible('provider_response'),
        ]);
    }

    public function resolve(Request $request, BillPayment $bill)
    {
        $data = $request->validate([
            'happened' => ['required', 'boolean'],
            'notes' => ['required', 'string', 'min:10', 'max:1000'],
            'token' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $bill = $this->bills->resolveReview($bill, (bool) $data['happened'], $request->user(), $data['notes'], $data['token'] ?? null);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return response()->json([
            'message' => $data['happened'] ? 'Marked as delivered.' : 'Refunded to the customer.',
            'bill_payment' => $bill,
        ]);
    }
}
