<?php

namespace App\Http\Middleware;

use App\Models\Transaction;
use App\Services\AccountLockService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckBalanceIntegrity
{
    public function __construct(private AccountLockService $accountLock) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return $next($request);
        }

        if ($user->ngn_balance < 0 || $user->usd_balance < 0) {
            $this->accountLock->lock(
                $user,
                "Negative balance detected — NGN: {$user->ngn_balance}, USD: {$user->usd_balance}",
                $request,
            );
            return $this->blockedResponse();
        }

        $this->assertReconciles($request, $user, 'NGN', 'ngn_balance');
        $this->assertReconciles($request, $user, 'USD', 'usd_balance');

        return $next($request);
    }

    private function assertReconciles(Request $request, $user, string $currency, string $balanceField): void
    {
        $credits = Transaction::where('user_id', $user->id)
            ->where('currency', $currency)
            ->where('type', 'credit')
            ->where('status', 'successful')
            ->sum('amount');

        $debits = Transaction::where('user_id', $user->id)
            ->where('currency', $currency)
            ->where('type', 'debit')
            ->where('status', 'successful')
            ->sum('total_amount');

        $expectedBalance = bcsub((string) $credits, (string) $debits, 2);

        if (bccomp($expectedBalance, (string) $user->{$balanceField}, 2) !== 0) {
            $this->accountLock->lock(
                $user,
                "{$currency} ledger mismatch — users table: {$user->{$balanceField}}, sum of credits/debits expects: {$expectedBalance}.",
                $request,
            );
            abort($this->blockedResponse());
        }
    }

    private function blockedResponse(): Response
    {
        return response()->json([
            'message' => 'There is an issue with your account. Please contact support.',
        ], 423);
    }
}