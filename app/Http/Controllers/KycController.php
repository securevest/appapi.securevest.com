<?php

namespace App\Http\Controllers;

use App\Http\Requests\Kyc\VerifyAddressRequest;
use App\Http\Requests\Kyc\VerifyBvnRequest;
use App\Http\Requests\Kyc\VerifyNinOtpRequest;
use App\Http\Requests\Kyc\VerifyNinRequest;
use App\Jobs\ProvisionVirtualAccountsJob;
use App\Mail\OtpMail;
use App\Services\ActivityLogger;
use App\Services\BankSimulatorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class KycController extends Controller
{
    private const NIN_OTP_MAX_ATTEMPTS = 5;
    private const NIN_OTP_EXPIRY_MINUTES = 10;
    private const NIN_OTP_RESEND_COOLDOWN_SECONDS = 30;

    public function __construct(private BankSimulatorService $bankSimulator) {}

    /**
     * Step 1a — validate the NIN against the (simulated) provider, then send
     * an OTP to the phone number linked to that NIN. Does NOT finalize
     * verification yet — that happens in confirmNinOtp().
     */
    public function verifyNin(VerifyNinRequest $request)
    {
        $user = $request->user();
        $nin = $request->validated()['nin'];

        if ($user->nin_verified_at) {
            throw ValidationException::withMessages([
                'nin' => ['Your NIN is already verified.'],
            ]);
        }

        // Resend cooldown — if an OTP for this exact flow was already sent
        // recently, don't hit the (simulated) NIN provider again needlessly.
        if (
            $user->otp_purpose === 'nin_phone_verification' &&
            $user->otp_expires_at &&
            $user->otp_expires_at->subMinutes(self::NIN_OTP_EXPIRY_MINUTES)
                ->diffInSeconds(now()) < self::NIN_OTP_RESEND_COOLDOWN_SECONDS
        ) {
            $wait = self::NIN_OTP_RESEND_COOLDOWN_SECONDS -
                $user->otp_expires_at->subMinutes(self::NIN_OTP_EXPIRY_MINUTES)->diffInSeconds(now());

            throw ValidationException::withMessages([
                'nin' => ["Please wait {$wait} seconds before requesting another code."],
            ]);
        }

        // Simulate a real NIN/NIMC lookup provider call.
        usleep(random_int(300_000, 600_000));

        if (random_int(1, 100) <= 2) {
            $this->logFailure($request, $user, 'nin_verification_failed', 'Simulated NIN provider error');
            throw ValidationException::withMessages([
                'nin' => ['We could not verify this NIN right now. Please try again.'],
            ]);
        }

        // Simulated provider returns the phone number linked to this NIN,
        // and the OTP is sent there — mirroring how NIMC/most real NIN
        // verification providers require phone-based OTP consent.
        $linkedPhone = $user->phone_number ?? '080XXXXXXXX';

        $code = (string) random_int(100000, 999999);

        // Stash the submitted NIN in cache until OTP confirms it — the
        // `nin` column itself is only written once verification is final.
        cache()->put(
            "pending_nin_{$user->id}",
            $nin,
            now()->addMinutes(self::NIN_OTP_EXPIRY_MINUTES)
        );

        $user->forceFill([
            'otp_code' => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::NIN_OTP_EXPIRY_MINUTES),
            'otp_purpose' => 'nin_phone_verification',
            'otp_attempts' => 0,
        ])->save();

        // TODO: replace with a real SMS provider call (Termii, Africa's
        // Talking, Twilio, etc.). For now, simulated — log it so you can
        // read the code during testing instead of receiving a real SMS.
        Log::info("[SIMULATED SMS] OTP for NIN verification (user {$user->id}): {$code}");

        // Testing convenience only: since SMS is simulated, also email the
        // code so testers can actually receive it without server access.
        // Remove this once a real SMS provider is wired in — the phone-OTP
        // UX (masked phone shown below) is the intended real behavior.
        try {
            Mail::to($user->email)->send(new OtpMail($code, 'nin_phone_verification'));
        } catch (\Throwable $e) {
            report($e);
        }

        ActivityLogger::log(
            userId: $user->id,
            action: 'nin_otp_sent',
            description: 'NIN validated; OTP sent to linked phone number (simulated)',
            request: $request,
        );

        return response()->json([
            'message' => 'A verification code has been sent to your registered phone number.',
            'phone_hint' => $this->maskPhone($linkedPhone),
        ]);
    }

    /**
     * Step 1b — confirm the OTP sent in verifyNin(). Only on success does
     * this actually persist the NIN and bump the user to Tier 1.
     */
    public function confirmNinOtp(VerifyNinOtpRequest $request)
    {
        $user = $request->user();
        $code = $request->validated()['code'];

        if (
            !$user->otp_code ||
            $user->otp_purpose !== 'nin_phone_verification' ||
            !$user->otp_expires_at
        ) {
            throw ValidationException::withMessages([
                'code' => ['No pending NIN verification found. Please start again.'],
            ]);
        }

        if ($user->otp_attempts >= self::NIN_OTP_MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'code' => ['Too many attempts. Please request a new code.'],
            ]);
        }

        if ($user->otp_expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => ['This code has expired. Please request a new one.'],
            ]);
        }

        if (!Hash::check($code, $user->otp_code)) {
            $user->increment('otp_attempts');
            throw ValidationException::withMessages([
                'code' => ['Incorrect code.'],
            ]);
        }

        $pendingNin = cache()->get("pending_nin_{$user->id}");

        if (!$pendingNin) {
            throw ValidationException::withMessages([
                'code' => ['Your verification session expired. Please start again.'],
            ]);
        }

        $ninProviderData = $this->simulateNinProviderIdentity($pendingNin, $user);

        $user->forceFill([
            'nin' => $pendingNin,
            'nin_verified_at' => now(),
            'first_name' => $ninProviderData['first_name'],
            'last_name' => $ninProviderData['last_name'],
            'tier' => max($user->tier, 1),
            'otp_code' => null,
            'otp_expires_at' => null,
            'otp_purpose' => null,
            'otp_attempts' => 0,
        ])->save();

        cache()->forget("pending_nin_{$user->id}");

        ActivityLogger::log(
            userId: $user->id,
            action: 'nin_verified',
            description: 'NIN OTP confirmed; tier upgraded to 1',
            request: $request,
            metadata: ['first_name' => $ninProviderData['first_name'], 'last_name' => $ninProviderData['last_name']],
        );

        // Account provisioning happens here
        ProvisionVirtualAccountsJob::dispatch($user->id);

        ActivityLogger::log(
            userId: $user->id,
            action: 'virtual_accounts_provisioning_queued',
            description: 'Virtual account provisioning job dispatched',
            request: $request,
        );

        return response()->json([
            'message' => 'NIN verified successfully. Your accounts are being set up.',
            'tier' => $user->tier,
            'full_name' => trim($ninProviderData['first_name'] . ' ' . $ninProviderData['last_name']),
        ]);
    }

    /**
     * Simulates a NIN/NIMC lookup provider returning the full legal name
     * tied to this NIN. Real integration: replace entirely with the actual
     * provider response — never generate a name locally in production.
     */
    private function simulateNinProviderIdentity(string $nin, $user): array
    {
        // If the user already has a name on file (e.g. from an earlier step),
        // keep it rather than overwriting with a fake generated one — this
        // only fires for genuinely new/unnamed users in the simulation.
        if ($user->first_name && $user->last_name) {
            return ['first_name' => $user->first_name, 'last_name' => $user->last_name];
        }

        $firstNames = ['Oluwaseun', 'Chidinma', 'Ibrahim', 'Adaeze', 'Emeka', 'Folake', 'Kunle', 'Ngozi', 'Tunde', 'Amina'];
        $lastNames = ['Okafor', 'Adeyemi', 'Balogun', 'Eze', 'Yusuf', 'Nwosu', 'Bello', 'Ogunleye', 'Abubakar', 'Chukwu'];

        // Deterministic per-NIN, so the same NIN always resolves to the same
        // simulated name rather than changing on every retry.
        $seed = crc32($nin);
        mt_srand($seed);

        return [
            'first_name' => $firstNames[$seed % count($firstNames)],
            'last_name' => $lastNames[($seed >> 4) % count($lastNames)],
        ];
    }

    public function verifyBvn(VerifyBvnRequest $request)
    {
        $user = $request->user();
        $bvn = $request->validated()['bvn'];

        if (!$user->nin_verified_at) {
            throw ValidationException::withMessages([
                'bvn' => ['Please verify your NIN before verifying your BVN.'],
            ]);
        }

        if ($user->bvn_verified_at) {
            throw ValidationException::withMessages([
                'bvn' => ['Your BVN is already verified.'],
            ]);
        }

        usleep(random_int(400_000, 900_000));

        if (random_int(1, 100) <= 2) {
            $this->logFailure($request, $user, 'bvn_verification_failed', 'Simulated BVN provider error');
            throw ValidationException::withMessages([
                'bvn' => ['We could not verify this BVN right now. Please try again.'],
            ]);
        }

        $user->forceFill([
            'bvn' => $bvn,
            'bvn_verified_at' => now(),
            'tier' => max($user->tier, 2),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'bvn_verified',
            description: 'BVN verified successfully (simulated); tier upgraded to 2',
            request: $request,
        );

        return response()->json([
            'message' => 'BVN verified successfully.',
            'tier' => $user->tier,
        ]);
    }

    public function verifyAddress(VerifyAddressRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        if (!$user->bvn_verified_at) {
            throw ValidationException::withMessages([
                'address_line' => ['Please verify your BVN before verifying your address.'],
            ]);
        }

        if ($user->address_verified_at) {
            throw ValidationException::withMessages([
                'address_line' => ['Your address is already verified.'],
            ]);
        }

        usleep(random_int(200_000, 400_000));

        if (random_int(1, 100) <= 1) {
            $this->logFailure($request, $user, 'address_verification_failed', 'Simulated address provider error');
            throw ValidationException::withMessages([
                'address_line' => ['We could not verify this address right now. Please try again.'],
            ]);
        }

        $user->forceFill([
            'address_line' => $data['address_line'],
            'city' => $data['city'],
            'state' => $data['state'],
            'address_verified_at' => now(),
            'tier' => max($user->tier, 3),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'address_verified',
            description: 'Address verified successfully (simulated); tier upgraded to 3',
            request: $request,
        );

        return response()->json([
            'message' => 'Address verified successfully.',
            'tier' => $user->tier,
        ]);
    }

    public function accounts(Request $request)
    {
        $accounts = $request->user()->virtualAccounts()->where('status', 'active')->get();
        return response()->json(['accounts' => $accounts]);
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) return $phone;
        return substr($phone, 0, 3) . str_repeat('*', strlen($phone) - 6) . substr($phone, -3);
    }

    private function logFailure(Request $request, $user, string $action, string $reason): void
    {
        ActivityLogger::log(userId: $user->id, action: $action, description: $reason, request: $request);
    }
}