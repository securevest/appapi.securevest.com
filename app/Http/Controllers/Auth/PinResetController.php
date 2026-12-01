<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kyc\VerifySelfieRequest;
use App\Models\KycVerification;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Services\OtpService;
use App\Services\SecurityEvents;
use App\Services\Vfd\VfdClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Forgot PIN, for a customer who is signed in but can't remember their PIN.
 *
 *   POST pin/forgot/start    {password}                  emails a code
 *   POST pin/forgot/verify   {code}                      returns reset_token, selfie_required
 *   POST pin/forgot/selfie   {reset_token, selfie}       verified accounts: face match with the BVN photo
 *   POST pin/forgot/reset    {reset_token, new_pin}      sets the new PIN
 *
 * Proof needed: the password, a code sent to the account email, and on a
 * verified account (Tier 1+) a live selfie that matches the BVN photo.
 * Afterwards every other device is signed out and the customer is told.
 */
class PinResetController extends Controller
{
    private const TOKEN_MINUTES = 15;
    private const PASSWORD_TRIES = 5;

    public function __construct(private OtpService $otp, private VfdClient $vfd) {}

    public function start(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['password' => ['required', 'string']]);

        $triesKey = "pin_reset_password_tries:{$user->id}";
        $tries = (int) Cache::get($triesKey, 0);

        if ($tries >= self::PASSWORD_TRIES) {
            throw ValidationException::withMessages(['password' => ['Too many attempts. Please try again in an hour.']]);
        }

        if (!Hash::check($data['password'], $user->password)) {
            Cache::put($triesKey, $tries + 1, now()->addHour());

            if ($tries + 1 >= self::PASSWORD_TRIES) {
                SecurityEvents::record($user, 'pin_reset_password_locked', self::PASSWORD_TRIES . ' wrong passwords while resetting the PIN.', $request);
            }

            throw ValidationException::withMessages(['password' => ['Incorrect password.']]);
        }

        Cache::forget($triesKey);

        $this->otp->send($user, 'pin_reset');

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_reset_started',
            description: 'Forgot PIN: password confirmed, code sent',
            request: $request,
        );

        return response()->json(['message' => 'We sent a code to your email.']);
    }

    public function verify(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['code' => ['required', 'string', 'size:6']]);

        $this->otp->verify($user, $data['code'], 'pin_reset');

        $selfieRequired = (int) $user->tier >= 1;
        $token = bin2hex(random_bytes(32));

        Cache::put($this->key($user), [
            'token' => hash('sha256', $token),
            'selfie_required' => $selfieRequired,
            'selfie_passed' => false,
        ], now()->addMinutes(self::TOKEN_MINUTES));

        return response()->json([
            'reset_token' => $token,
            'selfie_required' => $selfieRequired,
            'selfie_available' => !$selfieRequired || $this->selfieAvailable(),
        ]);
    }

    public function selfie(VerifySelfieRequest $request)
    {
        $user = $request->user();
        $state = $this->state($user, (string) $request->input('reset_token'));

        if (!$state['selfie_required'] || $state['selfie_passed']) {
            return response()->json(['message' => 'Selfie not needed.']);
        }

        if (!$this->selfieAvailable()) {
            abort(503, 'We cannot check your selfie right now. Please try again later or contact support.');
        }

        $bvn = $user->bvn;
        if (!$bvn) {
            abort(409, 'Your account has no BVN on file. Please contact support.');
        }

        $attemptsKey = "pin_reset_selfie_attempts:{$user->id}";
        $attempts = (int) Cache::get($attemptsKey, 0);

        if ($attempts >= (int) config('kyc.selfie_attempts_per_hour', 5)) {
            throw ValidationException::withMessages(['selfie' => ['Too many attempts. Please try again in an hour.']]);
        }

        Cache::put($attemptsKey, $attempts + 1, now()->addHour());

        $lock = Cache::lock('pin-reset-selfie:' . $user->id, 120);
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
                SecurityEvents::record($user, 'pin_reset_selfie_failed', 'Forgot PIN: selfie did not match the BVN photo.', $request);

                throw ValidationException::withMessages(['selfie' => ['Your selfie does not match the photo on your BVN. Try again in good light.']]);
            }

            $this->record($request, $user, 'passed', '00', $match['similarity_score'], null);
            Cache::forget($attemptsKey);

            $state['selfie_passed'] = true;
            Cache::put($this->key($user), $state, now()->addMinutes(self::TOKEN_MINUTES));
        } finally {
            $lock->release();
        }

        return response()->json(['message' => 'Thanks. Now choose your new PIN.']);
    }

    public function reset(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'reset_token' => ['required', 'string'],
            'new_pin' => ['required', 'digits:4'],
        ]);

        $state = $this->state($user, $data['reset_token']);

        if ($state['selfie_required'] && !$state['selfie_passed']) {
            throw ValidationException::withMessages(['selfie' => ['Please take the selfie first.']]);
        }

        Cache::forget($this->key($user));

        $user->forceFill([
            'pin' => Hash::make($data['new_pin']),
            'pin_set_at' => now(),
        ])->save();

        // Clear both lockout counters (PinGuard and the older VerifiesPin trait).
        foreach (["pin_attempts_{$user->id}", "pin_lockout_until_{$user->id}", "pin_lockout_{$user->id}"] as $key) {
            Cache::forget($key);
        }

        // Every other device is signed out.
        $token = $user->currentAccessToken();
        $current = $token instanceof \Laravel\Sanctum\PersonalAccessToken ? $token->getKey() : null;
        $user->tokens()->when($current, fn ($q) => $q->whereKeyNot($current))->delete();

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_reset',
            description: 'PIN reset through Forgot PIN',
            request: $request,
        );

        SecurityEvents::record($user, 'pin_reset', 'The customer reset their PIN through Forgot PIN.', $request, oncePerWindow: false);

        CustomerNotifier::send($user->id, 'security', 'PIN changed', 'Your PIN was reset and other devices were signed out. If this was not you, contact support now.');

        try {
            Mail::raw(
                "Hello,\n\nThe PIN on your SecureVest account was reset on "
                . now()->timezone('Africa/Lagos')->format('j M Y, g:i a')
                . ". Any other devices were signed out.\n\nIf you did not do this, contact SecureVest support immediately.\n\nSecureVest",
                fn ($m) => $m->to($user->email)->subject('Your SecureVest PIN was reset'),
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => 'Your new PIN is set.']);
    }

    private function key(User $user): string
    {
        return "pin_reset:{$user->id}";
    }

    /** The reset in progress for this token, or a 422. */
    private function state(User $user, string $token): array
    {
        $state = Cache::get($this->key($user));

        if (!is_array($state) || $token === '' || !hash_equals($state['token'], hash('sha256', $token))) {
            throw ValidationException::withMessages(['reset_token' => ['This reset has expired. Please start again.']]);
        }

        return $state;
    }

    private function selfieAvailable(): bool
    {
        return (bool) config('vfd.enabled') && $this->vfd->kycConfigured();
    }

    private function record(Request $request, User $user, string $outcome, ?string $code, ?float $score, ?string $message): void
    {
        try {
            KycVerification::create([
                'user_id' => $user->id,
                'step' => 'pin_reset',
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
