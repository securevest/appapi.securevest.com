<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\TransactionCategory;
use Illuminate\Http\Request;

class TransactionController extends Controller
{

    public function recent(Request $request)
    {
        $limit = min((int) $request->query('limit', 10), 50);

        $transactions = Transaction::where('user_id', $request->user()->id)
            ->with(['category', 'beneficiary'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Transaction $t) => $this->formatForClient($t));

        return response()->json(['transactions' => $transactions]);
    }

    public function index(Request $request)
    {
        $query = Transaction::where('user_id', $request->user()->id)
            ->with(['category', 'beneficiary']);

        if ($request->filled('category')) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $request->query('category')));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $transactions = $query->orderByDesc('id')->paginate(20);

        $transactions->getCollection()->transform(fn (Transaction $t) => $this->formatForClient($t));

        return response()->json($transactions);
    }

    public function categories()
    {
        return response()->json([
            'categories' => TransactionCategory::where('is_active', true)->orderBy('name')->get(['name', 'slug', 'icon']),
        ]);
    }

    /**
     * Shapes a Transaction row into exactly what the Flutter dashboard's
     * TransactionTile needs — a human-readable title, subtitle (formatted
     * date/time), amount, and credit/debit type — rather than exposing
     * every raw column (balance snapshots, provider payloads, etc.) that
     * the home screen has no use for.
     */
    private function formatForClient(Transaction $t): array
    {
        return [
            'id' => $t->id,
            'reference' => $t->reference,
            'title' => $this->buildTitle($t),
            'subtitle' => $this->formatDate($t->created_at),
            'amount' => (float) $t->amount,
            'type' => $t->type,
            'status' => $t->status,
            'currency' => $t->currency,
        ];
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
        if ($date->isToday()) {
            return 'Today, ' . $date->format('h:i A');
        }

        if ($date->isYesterday()) {
            return 'Yesterday, ' . $date->format('h:i A');
        }

        return $date->format('M j, h:i A');
    }


    
}