<?php

namespace App\Http\Controllers;

use App\Http\Requests\Kyc\VerifyAddressRequest;
use App\Http\Requests\Kyc\VerifyBvnRequest;
use App\Http\Requests\Kyc\VerifyNinRequest;
use App\Http\Requests\Kyc\VerifySelfieRequest;
use App\Models\KycVerification;
use App\Models\UserNotification;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Services\DeviceTrust;
use App\Services\CustomerRiskScoringService;
use App\Services\Kyc\AddressReviewService;
use App\Services\ReferralRewardService;
use App\Services\TierLimits;
use App\Services\TierLimitService;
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
 *   Tier 2  POST kyc/verify-nin     VFD NIN lookup -> name (and date of birth) must match
 *                                   the BVN identity -> VFD account upgraded -> Tier 2
 *   Tier 3  POST kyc/verify-address address + proof document -> compliance reviews it
 *                                   in the dashboard -> VFD account upgraded -> Tier 3
 *
 *   GET kyc/status                  where the customer is, and what's next
 *   GET kyc/tiers                   every tier: limits, what it needs, and how far they are
 *
 * Every check is recorded in kyc_verifications. Selfies are never stored.
 * The full BVN and NIN are never logged and are encrypted even in the cache.
 */
class KycController extends Controller
{
    public function __construct(
        private VfdClient $vfd,
        private ReferralRewardService $referrals,
        private CustomerRiskScoringService $risk,
        private AddressReviewService $addresses,
        private TierLimits $limits,
        private TierLimitService $usage,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // Status
    // ─────────────────────────────────────────────────────────────────────
    public function status(Request $request)
    {
        $user = $request->user();
        $nextStep = $this->nextStep($user);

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
            'daily_limit' => (int) $this->limits->dailyLimit((int) $user->tier),
            'verification_available' => $this->available($user),
            'address_review' => $this->addressReview($user),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Account limits screen: every tier, its limits and what it needs
    // ─────────────────────────────────────────────────────────────────────
    public function tiers(Request $request)
    {
        $user = $request->user();
        $tier = (int) $user->tier;
        $review = $this->addressReview($user);
        $limits = collect($this->limits->table())->keyBy('tier');

        $requirements = [
            1 => [
                ['key' => 'bvn', 'label' => 'Bank Verification Number (BVN)', 'done' => (bool) $user->bvn_verified_at],
                ['key' => 'selfie', 'label' => 'A selfie that matches your BVN photo', 'done' => (bool) $user->bvn_verified_at],
            ],
            2 => [
                ['key' => 'nin', 'label' => 'National Identification Number (NIN) in the same name as your BVN', 'done' => (bool) $user->nin_verified_at],
            ],
            3 => [
                ['key' => 'address', 'label' => 'Proof of address: a utility bill, bank statement, tenancy agreement or government letter from the last 3 months', 'done' => (bool) $user->address_verified_at],
            ],
        ];

        $tiers = [];

        foreach ([1, 2, 3] as $t) {
            $status = match (true) {
                $tier >= $t => $t === $tier ? 'current' : 'completed',
                $t === 3 && ($review['status'] ?? null) === 'pending' && $tier === 2 => 'in_review',
                $t === $tier + 1 => 'next',
                default => 'locked',
            };

            $tiers[] = [
                'tier' => $t,
                'name' => "Tier {$t}",
                'status' => $status,
                'daily_limit' => $limits[$t]['daily_limit'],
                'max_balance' => $limits[$t]['max_balance'],
                'requirements' => $requirements[$t],
            ];
        }

        $spent = $tier > 0 ? $this->usage->amountSpentToday($user) : 0.0;
        $daily = $this->limits->dailyLimit($tier);

        return response()->json([
            'current_tier' => $tier,
            'daily_limit' => $daily,
            'max_balance' => $this->limits->maxBalance($tier),
            'spent_today' => $spent,
            'remaining_today' => max(0, round($daily - $spent, 2)),
            'next_step' => $this->nextStep($user),
            'address_review' => $review,
            'verification_available' => $this->available($user),
            'tiers' => $tiers,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Tier 1, step 1: BVN
    // ─────────────────────────────────────────────────────────────────────
    public function verifyBvn(VerifyBvnRequest $request)
    {
        $user = $request->user();
        $this->ensureAvailable($user);

        $data = $request->validated();

        if ($user->bvn_verified_at) {
            throw ValidationException::withMessages(['bvn' => ['Your BVN is already verified.']]);
        }

        // Test mode (testers only, while VFD is off): any details pass.
        if ($user->inTestMode()) {
            return $this->testBvn($user, $data);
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
        $user = $request->user();
        $this->ensureAvailable($user);

        if ($user->bvn_verified_at) {
            throw ValidationException::withMessages(['selfie' => ['Your identity is already verified.']]);
        }

        $pending = Cache::get($this->bvnKey($user->id));

        if (!is_array($pending) || (!$user->inTestMode() && empty($pending['bvn']))) {
            throw ValidationException::withMessages([
                'selfie' => ['Your BVN step has expired. Please enter your BVN again.'],
            ]);
        }

        if ($user->inTestMode()) {
            return $this->testSelfie($request, $user, $pending);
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

        // The selfie was taken on this phone, so it is trusted from now on.
        try {
            $device = app(DeviceTrust::class)->current($request);
            if ($device) {
                app(DeviceTrust::class)->trust($device);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        CustomerNotifier::send($user->id, UserNotification::KYC, "You're verified",
            'Your identity is confirmed and your account number is ready. You are on Tier 1.');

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
    // Tier 2: NIN -> match the BVN identity -> VFD upgrade
    // ─────────────────────────────────────────────────────────────────────
    public function verifyNin(VerifyNinRequest $request)
    {
        $user = $request->user();

        if (!$user->bvn_verified_at) {
            throw ValidationException::withMessages(['nin' => ['Please verify your BVN first.']]);
        }

        if ($user->nin_verified_at) {
            throw ValidationException::withMessages(['nin' => ['Your NIN is already verified.']]);
        }

        $this->ensureAvailable($user);

        if ($user->inTestMode()) {
            return $this->testNin($request, $user);
        }

        if (!$user->vfd_account_number) {
            Log::error('KYC NIN: Tier 1 customer has no VFD account number', ['user_id' => $user->id]);
            abort(409, 'Your account is still being set up. Please contact support.');
        }

        $nin = (string) $request->validated('nin');
        $ninHash = IdentityMatch::hash($nin);

        // One NIN, one SecureVest customer.
        if (User::where('nin_hash', $ninHash)->where('id', '!=', $user->id)->exists()) {
            $this->record($request, $user, 'nin_lookup', 'failed', null, null, 'NIN already linked to another account');

            throw ValidationException::withMessages([
                'nin' => ['This NIN is already linked to another SecureVest account. Please contact support if this is wrong.'],
            ]);
        }

        $lock = Cache::lock('kyc:' . $user->id, 120);

        if (!$lock->get()) {
            abort(429, 'Your verification is already being processed. Please wait.');
        }

        try {
            // A NIN that already matched (when only the VFD upgrade failed)
            // is not looked up again: each lookup is a paid call.
            $passed = Cache::get($this->ninKey($user->id));

            if (!is_array($passed) || ($passed['nin_hash'] ?? null) !== $ninHash) {
                $passed = $this->checkNin($request, $user, $nin, $ninHash);

                Cache::put($this->ninKey($user->id), $passed, now()->addMinutes((int) config('kyc.pending_minutes')));
            }

            // ── Raise the VFD account to Tier 2 so VFD's limits match ours ──
            $upgrade = $this->vfd->updateClient($user->vfd_account_number, ['nin' => $nin]);

            if (!$upgrade['success']) {
                $this->record($request, $user, 'account_upgrade', empty($upgrade['code']) ? 'error' : 'failed', $upgrade['code'] ?? null, null, $upgrade['message'] ?? null, ['tier' => 2]);

                Log::error('KYC NIN: identity matched but VFD upgrade failed', [
                    'user_id' => $user->id,
                    'code' => $upgrade['code'] ?? null,
                    'message' => $upgrade['message'] ?? null,
                ]);

                return response()->json([
                    'message' => 'Your NIN is confirmed, but we could not upgrade your account yet. Please tap Try again.',
                    'retry' => true,
                ], 502);
            }

            $this->record($request, $user, 'account_upgrade', 'passed', '00', null, null, ['tier' => 2]);

            DB::transaction(function () use ($user, $nin, $ninHash) {
                $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $locked->forceFill([
                    'nin' => $nin,
                    'nin_hash' => $ninHash,
                    'nin_verified_at' => now(),
                    'tier' => max((int) $locked->tier, 2),
                ])->save();
            });

            Cache::forget($this->ninKey($user->id));
            Cache::forget($this->ninAttemptsKey($user->id));
        } finally {
            $lock->release();
        }

        $user->refresh();

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_tier2_completed',
            description: 'Tier 2 completed: NIN matched the BVN identity; VFD account upgraded',
            request: $request,
            metadata: ['name_score' => $passed['name_score'] ?? null, 'dob_checked' => $passed['dob_checked'] ?? null],
        );

        try {
            $this->risk->assess($user);
        } catch (\Throwable $e) {
            report($e);
        }

        CustomerNotifier::send($user->id, UserNotification::KYC, "You're on Tier 2",
            'Your NIN is verified. Your daily limit is now ' . CustomerNotifier::money($this->limits->dailyLimit(2)) . '.');

        return response()->json([
            'message' => 'Your NIN is verified. You are now on Tier 2.',
            'tier' => (int) $user->tier,
            'next_step' => $user->address_verified_at ? 'complete' : 'address',
            'daily_limit' => (int) $this->limits->dailyLimit((int) $user->tier),
        ]);
    }

    /**
     * VFD NIN lookup, then the NIN record must belong to the person whose
     * BVN we already confirmed: same name, and same date of birth when VFD
     * returns one. Throws on any mismatch; returns the evidence on a pass.
     */
    private function checkNin(Request $request, User $user, string $nin, string $ninHash): array
    {
        $attemptsKey = $this->ninAttemptsKey($user->id);
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= (int) config('kyc.nin_attempts_per_hour')) {
            throw ValidationException::withMessages([
                'nin' => ['Too many attempts. Please try again in an hour.'],
            ]);
        }

        Cache::put($attemptsKey, $attempts + 1, now()->addHour());

        $lookup = $this->vfd->verifyNin($nin);

        if (!$lookup['success']) {
            $unreachable = empty($lookup['code']);
            $this->record($request, $user, 'nin_lookup', $unreachable ? 'error' : 'failed', $lookup['code'] ?? null, null, $lookup['message'] ?? null);

            if ($unreachable) {
                abort(503, 'We could not check your NIN right now. Please try again in a few minutes.');
            }

            throw ValidationException::withMessages([
                'nin' => ['We could not verify this NIN. Please check the number and try again.'],
            ]);
        }

        $hasName = !empty($lookup['first_name']) || !empty($lookup['last_name']);

        if (!$lookup['valid'] && !$hasName) {
            $this->record($request, $user, 'nin_lookup', 'failed', '00', null, 'NIN not found');

            throw ValidationException::withMessages([
                'nin' => ['We could not find this NIN. Please check the number and try again.'],
            ]);
        }

        // Name on the NIN record vs the name confirmed from the BVN.
        $nameScore = IdentityMatch::nameScore(
            (string) $user->first_name, (string) $user->last_name,
            $lookup['first_name'], $lookup['middle_name'], $lookup['last_name'],
        );

        if ($nameScore < (float) config('kyc.nin_name_match_threshold')) {
            $this->record($request, $user, 'nin_lookup', 'failed', '00', $nameScore, 'Name on NIN does not match BVN');

            throw ValidationException::withMessages([
                'nin' => ['The name on this NIN does not match the name on your BVN. If your names differ, please update them with NIMC or your bank, or contact support.'],
            ]);
        }

        // Date of birth, when VFD returns it.
        $ninDob = IdentityMatch::parseDate($lookup['date_of_birth']);
        $bvnDob = $user->date_of_birth ? substr((string) $user->date_of_birth, 0, 10) : null;
        $dobChecked = $ninDob !== null && $bvnDob !== null;

        if ($dobChecked && $ninDob !== $bvnDob) {
            $this->record($request, $user, 'nin_lookup', 'failed', '00', $nameScore, 'Date of birth on NIN does not match BVN');

            throw ValidationException::withMessages([
                'nin' => ['The date of birth on this NIN does not match your BVN. Please contact support.'],
            ]);
        }

        $this->record($request, $user, 'nin_lookup', 'passed', '00', $nameScore, $dobChecked ? 'Name and date of birth matched BVN' : 'Name matched BVN', [
            'dob_checked' => $dobChecked,
            'nin_last4' => substr($nin, -4),
        ]);

        return [
            'nin_hash' => $ninHash,
            'name_score' => $nameScore,
            'dob_checked' => $dobChecked,
        ];
    }

    public function confirmNinOtp(Request $request)
    {
        abort(410, 'This step is no longer used. Please update the SecureVest app.');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Tier 3: address + proof -> compliance review
    // ─────────────────────────────────────────────────────────────────────
    public function verifyAddress(VerifyAddressRequest $request)
    {
        $user = $request->user();

        if ($user->inTestMode()) {
            return $this->testAddress($request, $user);
        }

        $submission = $this->addresses->submit($user, $request->safe()->except('document'), $request->file('document'), $request);

        return response()->json([
            'message' => 'Thank you. Our team will review your document, usually within one working day.',
            'tier' => (int) $user->tier,
            'next_step' => 'address',
            'address_review' => $this->addressReview($user),
            'submission_id' => $submission->id,
        ], 202);
    }

    public function accounts(Request $request)
    {
        $accounts = $request->user()->virtualAccounts()->where('status', 'active')->get();

        return response()->json(['accounts' => $accounts]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────
    private function available(?User $user = null): bool
    {
        if ($user && $user->inTestMode()) {
            return true;
        }

        return (bool) config('vfd.enabled') && $this->vfd->kycConfigured();
    }

    private function ensureAvailable(?User $user = null): void
    {
        if (!$this->available($user)) {
            abort(503, 'Identity verification is temporarily unavailable. Please try again later.');
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Test mode: testers only, while VFD is off. Nothing is sent to VFD,
    // nothing is recorded as a real check, no referral reward is paid and
    // no risk score is made.
    // ─────────────────────────────────────────────────────────────────────
    private function testBvn(User $user, array $data)
    {
        Cache::put($this->bvnKey($user->id), [
            'test' => true,
            'first_name' => $data['first_name'],
            'middle_name' => null,
            'last_name' => $data['last_name'],
            'date_of_birth' => $data['date_of_birth'],
            'gender' => null,
        ], now()->addMinutes((int) config('kyc.pending_minutes')));

        return response()->json([
            'message' => 'BVN confirmed. Now take a selfie to finish.',
            'next_step' => 'selfie',
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'expires_in' => (int) config('kyc.pending_minutes') * 60,
        ]);
    }

    private function testSelfie(Request $request, User $user, array $pending)
    {
        DB::transaction(function () use ($user, $pending) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            // A made-up 10-digit number starting 99, never a real VFD account.
            $number = '99' . str_pad((string) $locked->id, 8, '0', STR_PAD_LEFT);
            $name = trim($this->properCase($pending['first_name']) . ' ' . $this->properCase($pending['last_name']));

            $locked->forceFill([
                'first_name' => $this->properCase($pending['first_name']) ?: $locked->first_name,
                'last_name' => $this->properCase($pending['last_name']) ?: $locked->last_name,
                'date_of_birth' => $pending['date_of_birth'],
                'bvn_verified_at' => now(),
                'tier' => max((int) $locked->tier, 1),
                'vfd_account_number' => $number,
                'vfd_account_name' => $name,
                'vfd_account_created_at' => now(),
            ])->save();

            VirtualAccount::updateOrCreate(
                ['user_id' => $locked->id, 'bank_code' => config('kyc.vfd_nip_code')],
                [
                    'bank_name' => config('kyc.vfd_bank_name'),
                    'account_number' => $number,
                    'account_name' => $name,
                    'provider' => 'test',
                    'provider_reference' => null,
                    'provider_response' => ['test' => true],
                    'status' => 'active',
                    'failure_reason' => null,
                ],
            );
        });

        Cache::forget($this->bvnKey($user->id));
        Cache::forget($this->faceKey($user->id));

        $user->refresh();

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_tier1_completed',
            description: 'TEST MODE: Tier 1 completed without VFD',
            request: $request,
        );

        CustomerNotifier::send($user->id, UserNotification::KYC, "You're verified",
            'Test mode: your test account is ready. You are on Tier 1.');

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

    private function testNin(Request $request, User $user)
    {
        $user->forceFill([
            'nin_verified_at' => now(),
            'tier' => max((int) $user->tier, 2),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_tier2_completed',
            description: 'TEST MODE: Tier 2 completed without VFD',
            request: $request,
        );

        return response()->json([
            'message' => 'Your NIN is verified. You are now on Tier 2.',
            'tier' => (int) $user->tier,
            'next_step' => $user->address_verified_at ? 'complete' : 'address',
            'daily_limit' => (int) $this->limits->dailyLimit((int) $user->tier),
        ]);
    }

    private function testAddress(Request $request, User $user)
    {
        $user->forceFill([
            'address_verified_at' => now(),
            'tier' => max((int) $user->tier, 3),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_tier3_completed',
            description: 'TEST MODE: Tier 3 approved without a review',
            request: $request,
        );

        return response()->json([
            'message' => 'Your address is verified. You are now on Tier 3.',
            'tier' => (int) $user->tier,
            'next_step' => 'complete',
            'address_review' => null,
        ]);
    }

    private function bvnKey(int $userId): string
    {
        return 'kyc_bvn_pending:' . $userId;
    }

    private function faceKey(int $userId): string
    {
        return 'kyc_face_passed:' . $userId;
    }

    private function nextStep(User $user): string
    {
        $bvnPending = !$user->bvn_verified_at && is_array(Cache::get($this->bvnKey($user->id)));

        return match (true) {
            !$user->bvn_verified_at => $bvnPending ? 'selfie' : 'bvn',
            !$user->nin_verified_at => 'nin',
            !$user->address_verified_at => 'address',
            default => 'complete',
        };
    }

    /** The latest Tier 3 submission as the customer sees it, or null. */
    private function addressReview(User $user): ?array
    {
        if ($user->address_verified_at) {
            return null;
        }

        $latest = $this->addresses->latestFor($user);

        if (!$latest) {
            return null;
        }

        return [
            'status' => $latest->status,
            'submitted_at' => $latest->created_at?->toIso8601String(),
            'reviewed_at' => $latest->reviewed_at?->toIso8601String(),
            'rejection_reason' => $latest->status === 'rejected' ? $latest->rejection_reason : null,
        ];
    }

    private function ninKey(int $userId): string
    {
        return 'kyc_nin_passed:' . $userId;
    }

    private function ninAttemptsKey(int $userId): string
    {
        return 'kyc_nin_attempts:' . $userId;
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
