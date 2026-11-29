<?php

namespace App\Http\Controllers;

use App\Http\Requests\Kyc\VerifyBvnRequest;
use App\Http\Requests\Kyc\VerifySelfieRequest;
use App\Models\KycVerification;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\ActivityLogger;
use App\Services\CustomerRiskScoringService;
use App\Services\ReferralRewardService;
use App\Services\Vfd\VfdClient;
use App\Support\IdentityMatch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * KYC against VFD Microfinance Bank.
 *
 *   Tier 1  POST kyc/verify-bvn     BVN + date of birth + name -> VFD BVN lookup
 *           POST kyc/verify-selfie  liveness -> face match vs BVN photo -> VFD account opened
 *   Tier 2  NIN                     (next piece)
 *   Tier 3  address + proof         (next piece)
 *
 *   GET kyc/status                  where the customer is, and what's next
 *
 * Every check is recorded in kyc_verifications. Selfies are never stored.
 * The full BVN is never logged and is encrypted even in the cache.
 */
class KycController extends Controller
{
    public function __construct(
        private VfdClient $vfd,
        private ReferralRewardService $referrals,
        private CustomerRiskScoringService $risk,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // Status
    // ─────────────────────────────────────────────────────────────────────
    public function status(Request $request)
    {
        $user = $request->user();
        $bvnPending = !$user->bvn_verified_at && is_array(Cache::get($this->bvnKey($user->id)));

        $nextStep = match (true) {
            !$user->bvn_verified_at => $bvnPending ? 'selfie' : 'bvn',
            !$user->nin_verified_at => 'nin',
            !$user->address_verified_at => 'address',
            default => 'complete',
        };

        return response()->json([
            'tier' => (int) $user->tier,
            'next_step' => $nextStep,
            'bvn_verified' => (bool) $user->bvn_verified_at,
            'nin_verified' => (bool) $user->nin_verified_at,
            'address_verified' => (bool) $user->address_verified_at,
            'account' => $user->vfd_account_number ? [
                'bank_name' => config('kyc.vfd_bank_name'),
                'account_number' => $user->vfd_account_number,
                'account_name' => $user->vfd_account_name,
            ] : null,
            'daily_limit' => (int) (config('kyc.daily_limits')[(int) $user->tier] ?? 0),
            'verification_available' => $this->available(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Tier 1, step 1: BVN
    // ─────────────────────────────────────────────────────────────────────
    public function verifyBvn(VerifyBvnRequest $request)
    {
        $this->ensureAvailable();

        $user = $request->user();
        $data = $request->validated();

        if ($user->bvn_verified_at) {
            throw ValidationException::withMessages(['bvn' => ['Your BVN is already verified.']]);
        }

        // One BVN, one SecureVest customer.
        $bvnHash = IdentityMatch::hash($data['bvn']);

        if (User::where('bvn_hash', $bvnHash)->where('id', '!=', $user->id)->exists()) {
            $this->record($request, $user, 'bvn_lookup', 'failed', null, null, 'BVN already linked to another account');

            throw ValidationException::withMessages([
                'bvn' => ['This BVN is already linked to another SecureVest account. Please contact support if this is wrong.'],
            ]);
        }

        $lookup = $this->vfd->getClientByBvn($data['bvn']);

        if (!$lookup['success']) {
            $unreachable = empty($lookup['code']);
            $this->record($request, $user, 'bvn_lookup', $unreachable ? 'error' : 'failed', $lookup['code'] ?? null, null, $lookup['message'] ?? null);

            if ($unreachable) {
                abort(503, 'We could not check your BVN right now. Please try again in a few minutes.');
            }

            throw ValidationException::withMessages([
                'bvn' => ['We could not verify this BVN. Please check the number and try again.'],
            ]);
        }

        // Date of birth must match exactly.
        $recordDob = IdentityMatch::parseDate($lookup['date_of_birth']);

        if (!$recordDob || $recordDob !== $data['date_of_birth']) {
            $this->record($request, $user, 'bvn_lookup', 'failed', '00', null, 'Date of birth does not match BVN record');

            throw ValidationException::withMessages([
                'date_of_birth' => ['This date of birth does not match your BVN record.'],
            ]);
        }

        // Name must match the BVN record closely.
        $nameScore = IdentityMatch::nameScore(
            $data['first_name'], $data['last_name'],
            $lookup['first_name'], $lookup['middle_name'], $lookup['last_name'],
        );

        if ($nameScore < (float) config('kyc.name_match_threshold')) {
            $this->record($request, $user, 'bvn_lookup', 'failed', '00', $nameScore, 'Name does not match BVN record');

            throw ValidationException::withMessages([
                'first_name' => ['The name you entered does not match your BVN record. Enter it exactly as it appears on your BVN.'],
            ]);
        }

        // Hold the confirmed identity for the selfie step. The BVN is
        // encrypted even here, so it never sits in plain text in Redis.
        Cache::put($this->bvnKey($user->id), [
            'bvn' => Crypt::encryptString($data['bvn']),
            'bvn_hash' => $bvnHash,
            'first_name' => $lookup['first_name'],
            'middle_name' => $lookup['middle_name'],
            'last_name' => $lookup['last_name'],
            'date_of_birth' => $recordDob,
            'gender' => $lookup['gender'],
            'name_score' => $nameScore,
        ], now()->addMinutes((int) config('kyc.pending_minutes')));

        Cache::forget($this->faceKey($user->id));

        $this->record($request, $user, 'bvn_lookup', 'passed', '00', $nameScore, 'BVN, date of birth and name matched');

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_bvn_confirmed',
            description: 'BVN confirmed with VFD (name and date of birth matched)',
            request: $request,
        );

        return response()->json([
            'message' => 'BVN confirmed. Now take a selfie to finish.',
            'next_step' => 'selfie',
            'first_name' => $lookup['first_name'],
            'last_name' => $lookup['last_name'],
            'expires_in' => (int) config('kyc.pending_minutes') * 60,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Tier 1, step 2: selfie -> liveness -> face match -> VFD account
    // ─────────────────────────────────────────────────────────────────────
    public function verifySelfie(VerifySelfieRequest $request)
    {
        $this->ensureAvailable();

        $user = $request->user();

        if ($user->bvn_verified_at) {
            throw ValidationException::withMessages(['selfie' => ['Your identity is already verified.']]);
        }

        $pending = Cache::get($this->bvnKey($user->id));

        if (!is_array($pending)) {
            throw ValidationException::withMessages([
                'selfie' => ['Your BVN step has expired. Please enter your BVN again.'],
            ]);
        }

        $lock = Cache::lock('kyc:' . $user->id, 180);

        if (!$lock->get()) {
            abort(429, 'Your verification is already being processed. Please wait.');
        }

        try {
            $bvn = Crypt::decryptString($pending['bvn']);
            $face = Cache::get($this->faceKey($user->id));

            // ── Liveness and face match (skipped on a retry after they passed) ──
            if (!is_array($face)) {
                $attemptsKey = 'kyc_selfie_attempts:' . $user->id;
                $attempts = (int) Cache::get($attemptsKey, 0);

                if ($attempts >= (int) config('kyc.selfie_attempts_per_hour')) {
                    throw ValidationException::withMessages([
                        'selfie' => ['Too many attempts. Please try again in an hour.'],
                    ]);
                }

                Cache::put($attemptsKey, $attempts + 1, now()->addHour());

                $image = $request->imageBase64();

                $liveness = $this->vfd->checkLiveness($image);

                if (!$liveness['success']) {
                    $this->record($request, $user, 'liveness', 'error', $liveness['code'] ?? null, null, $liveness['message'] ?? null);

                    // A VFD code means VFD read the image and refused it (usually quality).
                    if (!empty($liveness['code'])) {
                        throw ValidationException::withMessages([
                            'selfie' => ['We could not use this photo. Retake it facing the camera in good, even light, with your whole face in the frame.'],
                        ]);
                    }

                    abort(503, 'We could not check your selfie right now. Please try again in a few minutes.');
                }

                if ($liveness['probability'] <= (float) config('kyc.liveness_threshold')) {
                    $this->record($request, $user, 'liveness', 'failed', '00', $liveness['probability'], 'Not confirmed as a live photo', [
                        'quality' => $liveness['quality'],
                    ]);

                    throw ValidationException::withMessages([
                        'selfie' => ['We could not confirm this is a live photo. Retake the selfie yourself, facing the camera in good, even light, without sunglasses.'],
                    ]);
                }

                $this->record($request, $user, 'liveness', 'passed', '00', $liveness['probability'], null, ['quality' => $liveness['quality']]);

                $match = $this->vfd->matchImage($image, $bvn);

                if (!$match['success']) {
                    $this->record($request, $user, 'face_match', 'error', $match['code'] ?? null, null, $match['message'] ?? null);
                    abort(503, 'We could not check your selfie right now. Please try again in a few minutes.');
                }

                if (!$match['is_match']) {
                    $this->record($request, $user, 'face_match', 'failed', '00', $match['similarity_score'], 'Selfie does not match BVN photo');

                    throw ValidationException::withMessages([
                        'selfie' => ['Your selfie does not match the photo on your BVN. Retake it in good light, looking straight at the camera.'],
                    ]);
                }

                $this->record($request, $user, 'face_match', 'passed', '00', $match['similarity_score']);

                $face = ['liveness' => $liveness['probability'], 'similarity' => $match['similarity_score']];
                Cache::put($this->faceKey($user->id), $face, now()->addMinutes((int) config('kyc.pending_minutes')));
            }

            // ── Open the VFD account ──────────────────────────────────────
            $account = $this->vfd->createIndividualAccount($bvn, $pending['date_of_birth']);

            if (!$account['success']) {
                $this->record($request, $user, 'account_creation', empty($account['code']) ? 'error' : 'failed', $account['code'] ?? null, null, $account['message'] ?? null);

                Log::error('KYC: identity verified but VFD account creation failed', [
                    'user_id' => $user->id,
                    'code' => $account['code'] ?? null,
                    'message' => $account['message'] ?? null,
                ]);

                return response()->json([
                    'message' => 'Your identity is confirmed, but we could not open your account yet. Please tap Try again.',
                    'retry' => true,
                ], 502);
            }

            DB::transaction(function () use ($user, $pending, $bvn, $account) {
                $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $locked->forceFill([
                    'first_name' => $this->properCase($pending['first_name']) ?: $locked->first_name,
                    'last_name' => $this->properCase($pending['last_name']) ?: $locked->last_name,
                    'date_of_birth' => $pending['date_of_birth'],
                    'gender' => $pending['gender'] ?: $locked->gender,
                    'bvn' => $bvn,
                    'bvn_hash' => $pending['bvn_hash'],
                    'bvn_verified_at' => now(),
                    'tier' => max((int) $locked->tier, 1),
                    'vfd_account_number' => $account['account_number'],
                    'vfd_account_name' => $account['account_name'] ?: trim($pending['first_name'] . ' ' . $pending['last_name']),
                    'vfd_account_created_at' => now(),
                ])->save();

                VirtualAccount::updateOrCreate(
                    ['user_id' => $locked->id, 'bank_code' => config('kyc.vfd_nip_code')],
                    [
                        'bank_name' => config('kyc.vfd_bank_name'),
                        'account_number' => $account['account_number'],
                        'account_name' => $locked->vfd_account_name,
                        'provider' => 'vfd',
                        'provider_reference' => null,
                        'provider_response' => ['was_duplicate' => $account['was_duplicate']],
                        'status' => 'active',
                        'failure_reason' => null,
                    ],
                );
            });

            $this->record($request, $user, 'account_creation', 'passed', '00', null, null, [
                'account_last4' => substr($account['account_number'], -4),
                'was_duplicate' => $account['was_duplicate'],
            ]);

            Cache::forget($this->bvnKey($user->id));
            Cache::forget($this->faceKey($user->id));
            Cache::forget('kyc_selfie_attempts:' . $user->id);
        } finally {
            $lock->release();
        }

        $user->refresh();

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_tier1_completed',
            description: 'Tier 1 completed: BVN, liveness and face match passed; VFD account opened',
            request: $request,
            metadata: ['liveness' => $face['liveness'] ?? null, 'similarity' => $face['similarity'] ?? null],
        );

        // Referral reward is paid when the referred customer completes Tier 1.
        try {
            $this->referrals->handleKycCompleted($user);
        } catch (\Throwable $e) {
            report($e);
        }

        // Verified identity changes the customer's AML risk score.
        try {
            $this->risk->assess($user);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'message' => 'Your identity is verified and your SecureVest account is ready.',
            'tier' => (int) $user->tier,
            'next_step' => 'nin',
            'account' => [
                'bank_name' => config('kyc.vfd_bank_name'),
                'account_number' => $user->vfd_account_number,
                'account_name' => $user->vfd_account_name,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Tier 2 and 3: built in the next piece
    // ─────────────────────────────────────────────────────────────────────
    public function verifyNin(Request $request)
    {
        if (!$request->user()->bvn_verified_at) {
            throw ValidationException::withMessages(['nin' => ['Please verify your BVN first.']]);
        }

        abort(503, 'NIN verification will be available shortly.');
    }

    public function confirmNinOtp(Request $request)
    {
        abort(410, 'This step is no longer used. Please update the SecureVest app.');
    }

    public function verifyAddress(Request $request)
    {
        if (!$request->user()->nin_verified_at) {
            throw ValidationException::withMessages(['address_line' => ['Please verify your NIN first.']]);
        }

        abort(503, 'Address verification will be available shortly.');
    }

    public function accounts(Request $request)
    {
        $accounts = $request->user()->virtualAccounts()->where('status', 'active')->get();

        return response()->json(['accounts' => $accounts]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────
    private function available(): bool
    {
        return (bool) config('vfd.enabled') && $this->vfd->kycConfigured();
    }

    private function ensureAvailable(): void
    {
        if (!$this->available()) {
            abort(503, 'Identity verification is temporarily unavailable. Please try again later.');
        }
    }

    private function bvnKey(int $userId): string
    {
        return 'kyc_bvn_pending:' . $userId;
    }

    private function faceKey(int $userId): string
    {
        return 'kyc_face_passed:' . $userId;
    }

    private function properCase(?string $name): ?string
    {
        return $name ? mb_convert_case(trim($name), MB_CASE_TITLE) : null;
    }

    private function record(Request $request, User $user, string $step, string $outcome, ?string $code = null, ?float $score = null, ?string $message = null, array $meta = []): void
    {
        try {
            KycVerification::create([
                'user_id' => $user->id,
                'step' => $step,
                'outcome' => $outcome,
                'provider' => 'vfd',
                'provider_code' => $code,
                'score' => $score,
                'message' => $message ? mb_substr($message, 0, 255) : null,
                'meta' => $meta ?: null,
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}