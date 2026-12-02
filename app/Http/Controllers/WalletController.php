<?php

namespace App\Http\Controllers;

use App\Services\WalletBalanceService;
use Illuminate\Http\Request;

/**
 *   GET wallet/balance   the naira balance, live from the customer's VFD account
 *
 * {ngn_balance, source: vfd|wallet, pending, vfd_balance, wallet_balance, usd_balance}
 * Never fails because of VFD: it falls back to our record.
 */
class WalletController extends Controller
{
    public function __construct(private WalletBalanceService $balances) {}

    public function balance(Request $request)
    {
        return response()->json($this->balances->forUser($request->user()));
    }
}
