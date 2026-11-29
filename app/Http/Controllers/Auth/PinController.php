<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\CreatePinRequest;
use App\Http\Requests\Auth\VerifyPinRequest;
use App\Services\ActivityLogger;
use App\Services\PinGuard;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 *  - create() only works when NO PIN exists yet (finding AUTHZ-08). Changing
 *    a PIN goes through the OTP-protected account/pin/change flow.
 *  - verify() uses PinGuard, the same check transfers use, so a lockout from
 *    either place applies to both and raises a security event.
 */
class PinController extends Controller
{
    public function __construct(private PinGuard $pins) {}

    public function create(CreatePinRequest $request)
    {
        $user = $request->user();

        if ($user->pin) {
            ActivityLogger::log(
                userId: $user->id,
                action: 'pin_create_blocked',
                description: 'Attempt to overwrite an existing PIN via pin/create was blocked',
                request: $request,
            );

            throw ValidationException::withMessages([
                'pin' => ['A PIN is already set on this account. Use "Change PIN" to update it.'],
            ]);
        }

        $user->forceFill([
            'pin' => Hash::make($request->validated()['pin']),
            'pin_set_at' => now(),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_created',
            description: 'User set a transaction PIN',
            request: $request,
        );

        return response()->json(['message' => 'PIN created successfully.']);
    }

    public function verify(VerifyPinRequest $request)
    {
        $user = $request->user();

        $this->pins->check($user, (string) $request->validated()['pin'], $request);

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_verified',
            description: 'PIN verified successfully',
            request: $request,
        );

        return response()->json(['message' => 'PIN verified successfully.']);
    }
}