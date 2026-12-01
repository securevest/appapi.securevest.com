<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\TransactionCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class TransactionController extends Controller
{
    public function recent(Request $request)
    {
        $limit = min((int) $request->query('limit', 10), 50);

        $transactions = Transaction::where('user_id', $request->user()->id)
            ->with(['category', 'beneficiary', 'senderUser:id,username', 'recipientUser:id,username'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Transaction $t) => $this->formatForClient($t));

        return response()->json(['transactions' => $transactions]);
    }

    /**
     * Transaction history, 20 a page, newest first.
     *
     * Filters (all optional):
     *   category   slug from transactions/categories
     *   status     pending | successful | failed | reversed
     *   type       credit (money in) | debit (money out)
     *   currency   NGN | USD
     *   from, to   Y-m-d, Lagos dates, inclusive
     *   search     reference, description or the other person's name
     *
     * "summary" totals the successful money in and out for the same filters,
     * in Naira unless currency=USD.
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'category' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:pending,successful,failed,reversed'],
            'type' => ['nullable', 'in:credit,debit'],
            'currency' => ['nullable', 'in:NGN,USD'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = $this->filtered($request->user()->id, $data);

        $transactions = (clone $query)
            ->with(['category', 'beneficiary', 'senderUser:id,username', 'recipientUser:id,username'])
            ->orderByDesc('id')
            ->paginate(20);

        $transactions->getCollection()->transform(fn (Transaction $t) => $this->formatForClient($t));

        $currency = $data['currency'] ?? 'NGN';
        $totals = (clone $query)
            ->where('status', 'successful')
            ->where('currency', $currency)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) AS money_in")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END), 0) AS money_out")
            ->first();

        return response()->json($transactions->toArray() + [
            'summary' => [
                'currency' => $currency,
                'money_in' => round((float) ($totals->money_in ?? 0), 2),
                'money_out' => round((float) ($totals->money_out ?? 0), 2),
            ],
        ]);
    }

    private function filtered(int $userId, array $data)
    {
        $query = Transaction::where('user_id', $userId);

        if (!empty($data['category'])) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $data['category']));
        }

        foreach (['status', 'type', 'currency'] as $field) {
            if (!empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        // Dates are the customer's (Lagos) days, turned into the app's timezone.
        if (!empty($data['from'])) {
            $query->where('created_at', '>=', Carbon::createFromFormat('Y-m-d', $data['from'], 'Africa/Lagos')->startOfDay()->timezone(config('app.timezone')));
        }
        if (!empty($data['to'])) {
            $query->where('created_at', '<=', Carbon::createFromFormat('Y-m-d', $data['to'], 'Africa/Lagos')->endOfDay()->timezone(config('app.timezone')));
        }

        $search = trim((string) ($data['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $query->where(fn ($q) => $q
                ->where('reference', 'like', $like)
                ->orWhere('narration', 'like', $like)
                ->orWhereHas('beneficiary', fn ($b) => $b->where('account_name', 'like', $like)->orWhere('account_number', 'like', $like))
                ->orWhereHas('senderUser', fn ($u) => $u->where('username', 'like', $like))
                ->orWhereHas('recipientUser', fn ($u) => $u->where('username', 'like', $like)));
        }

        return $query;
    }

    public function categories()
    {
        return response()->json([
            'categories' => TransactionCategory::where('is_active', true)->orderBy('name')->get(['name', 'slug', 'icon']),
        ]);
    }

    /**
     * Shapes a Transaction row into what the Flutter app needs — both the
     * lightweight fields the dashboard list tiles use (title, subtitle,
     * amount, type), and the richer detail fields the Transaction Details
     * screen uses to show type-specific info (bill provider/recipient,
     * transfer beneficiary/bank, etc.). Detail fields are simply null/absent
     * when not applicable, so list views are unaffected.
     */
    private function formatForClient(Transaction $t): array
    {
        $categorySlug = $t->category?->slug;

        $data = [
            'id' => $t->id,
            'reference' => $t->reference,
            'title' => $this->buildTitle($t),
            'subtitle' => $this->formatDate($t->created_at),
            'narration' => $t->narration,
            'amount' => (float) $t->amount,
            'type' => $t->type,
            'status' => $t->status,
            'currency' => $t->currency,
            'provider' => $t->provider,
            'created_at' => $t->created_at?->toIso8601String(),
            'date' => $t->created_at?->copy()->timezone('Africa/Lagos')->toDateString(),
            'ip_address' => $t->ip_address,
            'category_slug' => $categorySlug,
        ];

        // Transfer-specific fields
        if ($t->beneficiary) {
            $data['recipient_name'] = $t->beneficiary->account_name;
            $data['bank_name'] = $t->beneficiary->bank_name;
            $data['account_number'] = $t->beneficiary->account_number;
        } elseif ($t->recipientUser) {
            $data['recipient_name'] = $t->recipientUser->username;
        } elseif ($t->senderUser) {
            $data['recipient_name'] = $t->senderUser->username;
        }

        // Bill payment-specific fields — only load the relation if this
        // transaction is actually a bill payment, to avoid an unnecessary
        // query on every other transaction type.
        if (in_array($categorySlug, ['airtime', 'data', 'electricity', 'cable'])) {
            $billPayment = \App\Models\BillPayment::where('transaction_id', $t->id)->first();
            if ($billPayment) {
                $data['bill_type'] = $billPayment->type;
                $data['bill_provider'] = $billPayment->provider;
                $data['bill_recipient'] = $billPayment->recipient;
                $data['plan_name'] = $billPayment->plan_name;
                $data['meter_type'] = $billPayment->meter_type;
            }
        }

        // Savings-specific fields
        if ($categorySlug === 'savings') {
            $savingsPlan = \App\Models\SavingsPlan::where('user_id', $t->user_id)
                ->where('id', $t->metadata['savings_plan_id'] ?? null)
                ->first();
            if ($savingsPlan) {
                $data['savings_plan_title'] = $savingsPlan->title;
            }
        }

        // Card-specific fields
        if ($categorySlug === 'cards') {
            $cardRequest = \App\Models\CardRequest::where('transaction_id', $t->id)->first();
            if ($cardRequest) {
                $data['card_type'] = $cardRequest->card_type;
                $data['card_currency'] = $cardRequest->currency;
                $data['card_scheme'] = $cardRequest->scheme;
            }
        }

        return $data;
    }

    private function buildTitle(Transaction $t): string
    {
        if ($t->narration) {
            return $t->narration;
        }

        if ($t->type === 'credit' && $t->senderUser) {
            return "Received from {$t->senderUser->username}";
        }

        if ($t->beneficiary) {
            return $t->type === 'debit'
                ? "Transfer to {$t->beneficiary->account_name}"
                : "Transfer from {$t->beneficiary->account_name}";
        }

        return match ($t->category?->slug) {
            'transfer' => $t->type === 'debit' ? 'Transfer sent' : 'Transfer received',
            'funding' => 'Wallet funding',
            'savings' => 'Savings contribution',
            'airtime' => 'Airtime purchase',
            'data' => 'Data purchase',
            'electricity' => 'Electricity bill',
            default => $t->type === 'debit' ? 'Debit' : 'Credit',
        };
    }

    private function formatDate($date): string
    {
        // The customer's clock, not the server's.
        $date = $date->copy()->timezone('Africa/Lagos');

        if ($date->isToday()) {
            return 'Today, ' . $date->format('h:i A');
        }

        if ($date->isYesterday()) {
            return 'Yesterday, ' . $date->format('h:i A');
        }

        return $date->format('M j, h:i A');
    }
}
