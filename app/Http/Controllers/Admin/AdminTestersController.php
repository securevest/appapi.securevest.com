<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tester;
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
