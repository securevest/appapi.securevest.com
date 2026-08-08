<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\SendOtpRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OtpService;

class OtpController extends Controller
{
    public function __construct(private OtpService $otpService) {}

    public function send(SendOtpRequest $request)
    {
        $validated = $request->validated();
        $user = User::where('email', $validated['email'])->firstOrFail();

        $this->otpService->send($user, $validated['purpose']);

        ActivityLogger::log(
            userId: $user->id,
            action: 'otp_sent',
            description: "OTP sent for {$validated['purpose']}",
            request: $request,
        );

        return response()->json([
            'message' => 'A verification code has been sent to your email.',
        ]);
    }

    public function verify(VerifyOtpRequest $request)
    {
        $validated = $request->validated();
        $user = User::where('email', $validated['email'])->firstOrFail();

        $this->otpService->verify($user, $validated['code'], $validated['purpose']);

        ActivityLogger::log(
            userId: $user->id,
            action: 'otp_verified',
            description: "OTP verified for {$validated['purpose']}",
            request: $request,
        );

        return response()->json([
            'message' => 'Verification successful.',
        ]);
    }
}