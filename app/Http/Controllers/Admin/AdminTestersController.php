<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tester;
use App\Models\User;
use App\Services\TestMoney;
use App\Services\TesterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Testers list (super admin). Routes are inside is.super_admin.
 */
class AdminTestersController extends Controller
{
    public function __construct(private TesterService $testers) {}

    public function index(): JsonResponse
    {
        $rows = Tester::orderByDesc('id')->get()->map(function (Tester $t) {
            $user = $this->testers->accountFor($t);

            return [
                'id' => $t->id,
                'email' => $t->email,
                'note' => $t->note,
                'added_at' => $t->created_at,
                'registered' => $user !== null,
                'user_id' => $user?->id,
                'status' => $user?->status,
            ];
        });

        return response()->json([
            'testers' => $rows,
            'test_mode_available' => $this->testers->vfdIsOff(),
            'open_accounts' => $this->testers->openCount(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:190'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);

        if (! $this->testers->vfdIsOff()) {
            return response()->json(['message' => 'Testers can only be added while VFD is off.'], 422);
        }

        $tester = $this->testers->add($data['email'], $request->user()->id, $data['note'] ?? null);

        return response()->json(['id' => $tester->id, 'email' => $tester->email], 201);
    }

    public function addMoney(Request $request, User $user, TestMoney $money): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'currency' => ['nullable', 'in:NGN,USD'],
        ]);

        if (! $user->inTestMode()) {
            return response()->json(['message' => 'Test money can only be added to a test account while VFD is off.'], 422);
        }

        $currency = $data['currency'] ?? 'NGN';
        $balance = $money->credit($user, (float) $data['amount'], $currency, $request);

        return response()->json([
            'message' => "Added {$currency} " . number_format((float) $data['amount'], 2) . ' of test money.',
            'new_balance' => $balance,
        ]);
    }

    public function end(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $closed = $this->testers->endTesting(trim($data['reason']));

        return response()->json([
            'message' => $closed === 0
                ? 'Testing ended. The testers list is cleared.'
                : "Testing ended. {$closed} test account" . ($closed === 1 ? ' was' : 's were') . ' closed and the testers list is cleared.',
            'closed' => $closed,
        ]);
    }

    public function destroy(Tester $tester): JsonResponse
    {
        if ($this->testers->accountFor($tester)) {
            return response()->json([
                'message' => 'This email already has an account. Use End testing to close it.',
            ], 422);
        }

        $tester->delete();

        return response()->json(['message' => 'Removed.']);
    }
}
