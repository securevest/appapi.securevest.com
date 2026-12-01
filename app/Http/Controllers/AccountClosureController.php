<?php

namespace App\Http\Controllers;

use App\Services\AccountClosure;
use App\Services\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Close Account.
 *
 *   GET  account/close   can it be closed, and what is left to do
 *   POST account/close   {password, reason, note?}
 */
class AccountClosureController extends Controller
{
    public function __construct(private AccountClosure $closure) {}

    public function check(Request $request)
    {
        $blockers = $this->closure->blockers($request->user());

        return response()->json([
            'can_close' => $blockers === [],
            'blockers' => $blockers,
            'reasons' => collect(AccountClosure::REASONS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
        ]);
    }

    public function close(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'password' => ['required', 'string'],
            'reason' => ['required', Rule::in(array_keys(AccountClosure::REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if (!Hash::check($data['password'], $user->password)) {
            SecurityEvents::record($user, 'close_account_wrong_password', 'Wrong password while trying to close the account.', $request);

            throw ValidationException::withMessages(['password' => ['Incorrect password.']]);
        }

        $this->closure->close($user, $data['reason'], isset($data['note']) ? trim($data['note']) : null, $request);

        return response()->json(['message' => 'Your account is closed.']);
    }
}
