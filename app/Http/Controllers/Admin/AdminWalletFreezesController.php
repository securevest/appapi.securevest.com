<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WalletFreeze;
use App\Services\WalletGuard;
use Illuminate\Http\Request;

/**
 * Wallets frozen because they held more than their VFD account.
 *
 *   GET  admin/wallet-freezes?status=active|lifted      super admin, finance, compliance
 *   GET  admin/users/{user}/wallet-freeze               super admin, finance, compliance
 *   POST admin/users/{user}/unfreeze-wallet {reason}    super admin, compliance
 */
class AdminWalletFreezesController extends Controller
{
    public function __construct(private WalletGuard $guard) {}

    public function index(Request $request)
    {
        $data = $request->validate(['status' => ['nullable', 'in:active,lifted']]);

        $freezes = WalletFreeze::with(['user:id,username,first_name,last_name,email,vfd_account_number', 'unfrozenBy:id,name,email'])
            ->when(($data['status'] ?? 'active') === 'active', fn ($q) => $q->whereNull('unfrozen_at'), fn ($q) => $q->whereNotNull('unfrozen_at'))
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json(['freezes' => $freezes]);
    }

    public function show(User $user)
    {
        return response()->json([
            'frozen' => $user->wallet_frozen_at !== null,
            'active' => $this->guard->activeFreeze($user),
            'history' => WalletFreeze::with('unfrozenBy:id,name,email')->where('user_id', $user->id)->orderByDesc('id')->limit(10)->get(),
        ]);
    }

    public function unfreeze(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);

        $this->guard->unfreeze($user, $request->user(), $data['reason'], $request);

        return response()->json(['message' => 'The wallet freeze has been lifted.']);
    }
}
