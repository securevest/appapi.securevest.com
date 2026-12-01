<?php

namespace App\Http\Controllers;

use App\Http\Requests\Kyc\VerifySelfieRequest;
use App\Models\KycVerification;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Services\DeviceTrust;
use App\Services\SecurityEvents;
use App\Services\Vfd\VfdClient;
use App\Support\DeviceName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * New-device check: a selfie, matched against the customer's BVN photo.
 *
 *   GET  device/status          does this phone need the check?
 *   POST device/verify-selfie   {selfie}: liveness, then face match with VFD
 */
class DeviceVerificationController extends Controller
{
    public function __construct(private DeviceTrust $trust, private VfdClient $vfd) {}

    public function status(Request $request)
    {
        $user = $request->user();
        $device = $this->trust->current($request);

        return response()->json([
            'verification_required' => $this->trust->needsCheck($user, $device),
            'device' => $device ? DeviceName::for($device) : null,
            'check_available' => $this->available(),
        ]);
    }

    public function verifySelfie(VerifySelfieRequest $request)
    {
        $user = $request->user();
        $device = $this->trust->current($request);

        if (!$this->trust->needsCheck($user, $device)) {
            return response()->json(['message' => 'This device is already confirmed.', 'verification_required' => false]);
        }

        if (!$this->available()) {
            abort(503, 'We cannot check your selfie right now. Please try again later.');
        }

        $bvn = $user->bvn;
        if (!$bvn) {
            abort(409, 'Your account has no BVN on file. Please contact support.');
        }

        $attemptsKey = 'device_selfie_attempts:' . $user->id;
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= (int) config('kyc.selfie_attempts_per_hour', 5)) {
            throw ValidationException::withMessages(['selfie' => ['Too many attempts. Please try again in an hour.']]);
        }

        Cache::put($attemptsKey, $attempts + 1, now()->addHour());

        $lock = Cache::lock('device-check:' . $user->id, 120);
        if (!$lock->get()) {
            abort(429, 'Your selfie is already being checked. Please wait.');
        }

        try {
            $image = $request->imageBase64();

            $liveness = $this->vfd->checkLiveness($image);

            if (!$liveness['success']) {
                $this->record($request, $user, 'error', $liveness['code'] ?? null, null, $liveness['message'] ?? 'Liveness check failed');

                if (!empty($liveness['code'])) {
                    throw ValidationException::withMessages(['selfie' => ['We could not use this photo. Retake it facing the camera in good, even light.']]);
                }

                abort(503, 'We cannot check your selfie right now. Please try again in a few minutes.');
            }

            if ($liveness['probability'] <= (float) config('kyc.liveness_threshold', 0.5)) {
                $this->record($request, $user, 'failed', '00', $liveness['probability'], 'Not confirmed as a live photo');

                throw ValidationException::withMessages(['selfie' => ['We could not confirm this is a live photo. Retake it yourself, facing the camera.']]);
            }

            $match = $this->vfd->matchImage($image, $bvn);

            if (!$match['success']) {
                $this->record($request, $user, 'error', $match['code'] ?? null, null, $match['message'] ?? 'Face match failed');
                abort(503, 'We cannot check your selfie right now. Please try again in a few minutes.');
            }

            if (!$match['is_match']) {
                $this->record($request, $user, 'failed', '00', $match['similarity_score'], 'Selfie does not match BVN photo');

                SecurityEvents::record($user, 'device_check_failed', 'New-device selfie did not match the BVN photo on ' . DeviceName::for($device), $request, $device->id);

                throw ValidationException::withMessages(['selfie' => ['Your selfie does not match the photo on your BVN. Try again in good light.']]);
            }

            $this->trust->trust($device);
            $this->record($request, $user, 'passed', '00', $match['similarity_score'], null);
            Cache::forget($attemptsKey);
        } finally {
            $lock->release();
        }

        $name = DeviceName::for($device);

        ActivityLogger::log(
            userId: $user->id,
            action: 'device_verified',
            description: "New device confirmed with a selfie: {$name}",
            request: $request,
            deviceId: $device->id,
        );

        CustomerNotifier::send($user->id, 'security', 'New device confirmed', "Your {$name} can now send money and pay bills.");

        return response()->json(['message' => 'Thanks. This device is now confirmed.', 'verification_required' => false]);
    }

    private function available(): bool
    {
        return (bool) config('vfd.enabled') && $this->vfd->kycConfigured();
    }

    private function record(Request $request, User $user, string $outcome, ?string $code, ?float $score, ?string $message): void
    {
        try {
            KycVerification::create([
                'user_id' => $user->id,
                'step' => 'device_check',
                'outcome' => $outcome,
                'provider' => 'vfd',
                'provider_code' => $code,
                'score' => $score,
                'message' => $message ? mb_substr($message, 0, 255) : null,
                'meta' => null,
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
