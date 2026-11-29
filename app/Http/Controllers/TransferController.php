<?php

namespace App\Http\Controllers;

use App\Exceptions\WalletBusyException;
use App\Http\Requests\Transfer\ResolveAccountRequest;
use App\Http\Requests\Transfer\SendToUserRequest;
use App\Http\Requests\Transfer\SendTransferRequest;
use App\Models\Beneficiary;
use App\Models\FavoriteBeneficiary;
use App\Models\Transaction;
use App\Models\TransferOrder;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\TierLimitService;
use App\Services\TransferService;
use App\Services\TransferSettings;
use App\Services\TransferSimulatorService;
use App\Services\Vfd\VfdBankService;
use App\Services\Vfd\VfdClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Transfers through VFD (see TransferService):
 *   - bank transfers: amount + VFD charge + stamp duty (from the threshold) + SecureVest fee
 *   - transfers between SecureVest customers: free
 * Charges are set by finance on the dashboard. Daily limits apply to the
 * amount plus charges. Responses:
 *   successful -> 200   processing -> 202   failed (money returned) -> 422
 */
class TransferController extends Controller
{
    private const PIN_MAX_ATTEMPTS = 5;
    private const PIN_LOCKOUT_MINUTES = 15;

    public function __construct(
        private TierLimitService $tierLimits,
        private TransferService $transfers,
        private TransferSettings $transferSettings,
        private VfdBankService $banks,
        private VfdClient $vfd,
    ) {}

    public function banks()
    {
        return response()->json(['banks' => $this->banks->all()]);
    }

    public function resolveAccount(ResolveAccountRequest $request)
    {
        $data = $request->validated();
        $bank = $this->banks->find($data['bank_code']);

        if (!$bank) {
            throw ValidationException::withMessages(['bank_code' => ['Unknown bank selected.']]);
        }

        if (config('vfd.enabled')) {
            $result = $this->vfd->resolveRecipient($data['account_number'], $bank['code']);

            if (!$result['success']) {
                throw ValidationException::withMessages(['account_number' => [$result['message']]]);
            }

            return response()->json(['account_name' => $result['account_name'], 'bank_name' => $bank['name']]);
        }

        // Local development only, while VFD is switched off.
        if (app()->environment(['local', 'development', 'testing'])) {
            $result = app(TransferSimulatorService::class)->resolveAccountName($data['account_number'], $bank['code']);

            if (!$result['success']) {
                throw ValidationException::withMessages(['account_number' => [$result['error']]]);
            }

            return response()->json(['account_name' => $result['account_name'], 'bank_name' => $bank['name']]);
        }

        throw ValidationException::withMessages(['account_number' => ['Account lookup is not available right now. Please try again later.']]);
    }

    public function recentBeneficiaries(Request $request)
    {
        $beneficiaries = $request->user()->beneficiaries()
            ->orderByDesc('last_used_at')
            ->limit(10)
            ->get();

        return response()->json(['beneficiaries' => $beneficiaries]);
    }

    /** Transfer to another bank. */
    public function send(SendTransferRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        if ($user->tier < 1) {
            throw ValidationException::withMessages(['amount' => ['Please verify your identity before sending money.']]);
        }

        $this->assertValidPin($user, (string) $data['pin']);

        $bank = $this->banks->find($data['bank_code']);

        if (!$bank) {
            throw ValidationException::withMessages(['bank_code' => ['Unknown bank selected.']]);
        }

        try {
            $order = $this->transfers->sendToBank(
                $user,
                $bank,
                $data['account_number'],
                $data['account_name'],
                (float) $data['amount'],
                $data['narration'] ?? null,
                $request,
            );
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return $this->orderResponse($order, $user, 'Transfer successful.');
    }

    /** Transfer to another SecureVest customer (free). */
    public function sendToUser(SendToUserRequest $request)
    {
        $sender = $request->user();
        $data = $request->validated();

        $recipient = User::where('username', $data['username'])->first();

        if (!$recipient) {
            throw ValidationException::withMessages(['username' => ['No SecureVest user found with this username.']]);
        }

        if ($recipient->id === $sender->id) {
            throw ValidationException::withMessages(['username' => ['You cannot send money to yourself.']]);
        }

        if ($recipient->tier < 1) {
            throw ValidationException::withMessages(['username' => ['This user has not verified their identity and cannot receive money yet.']]);
        }

        if ($sender->tier < 1) {
            throw ValidationException::withMessages(['amount' => ['Please verify your identity before sending money.']]);
        }

        $this->assertValidPin($sender, (string) $data['pin']);

        try {
            $order = $this->transfers->sendToUser($sender, $recipient, (float) $data['amount'], $data['narration'] ?? null, $request);
        } catch (WalletBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        return $this->orderResponse($order, $sender, "₦{$order->amount} sent to @{$recipient->username}.");
    }

    /**
     * Lets the sending UI look up a username before confirming.
     * Rate-limited in routes/api.php: it can reveal whether usernames exist.
     */
    public function resolveUser(Request $request)
    {
        $user = $request->user();

        $request->validate(['username' => ['required', 'string', 'max:50']]);

        $recipient = User::where('username', $request->input('username'))->first();

        if (!$recipient) {
            throw ValidationException::withMessages(['username' => ['No SecureVest user found with this username.']]);
        }

        if ($recipient->id === $user->id) {
            throw ValidationException::withMessages(['username' => ['You cannot send money to yourself.']]);
        }

        if ($recipient->tier < 1) {
            throw ValidationException::withMessages(['username' => ['This user has not verified their identity and cannot receive money yet.']]);
        }

        return response()->json([
            'username' => $recipient->username,
            'display_name' => trim(($recipient->first_name ?? '') . ' ' . ($recipient->last_name ?? '')) ?: $recipient->username,
        ]);
    }

    public function limits(Request $request)
    {
        $user = $request->user();
        $charges = $this->transferSettings->all();

        return response()->json([
            'tier' => $user->tier,
            'daily_limit' => $this->tierLimits->dailyLimitFor($user),
            'spent_today' => $this->tierLimits->amountSpentToday($user),
            'remaining_today' => $this->tierLimits->remainingDailyLimit($user),
            'max_balance' => $this->tierLimits->maxBalanceFor($user),
            'limit_includes_charges' => true,
            'bank_transfer_charges' => [
                'vfd_charge' => $charges['vfd_charge'],
                'stamp_duty' => $charges['stamp_duty'],
                'stamp_duty_from' => $charges['stamp_duty_threshold'],
                'securevest_fee' => $charges['securevest_fee'],
            ],
            'in_app_transfer_fee' => (float) config('transfers.in_app_fee', 0),
        ]);
    }

    public function recentUserRecipients(Request $request)
    {
        $recipients = Transaction::where('user_id', $request->user()->id)
            ->whereNotNull('recipient_user_id')
            ->where('type', 'debit')
            ->with('recipientUser')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->pluck('recipientUser')
            ->filter()
            ->unique('id')
            ->take(10)
            ->values()
            ->map(fn ($u) => [
                'username' => $u->username,
                'display_name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: $u->username,
            ]);

        return response()->json(['recipients' => $recipients]);
    }

    public function favorites(Request $request)
    {
        $user = $request->user();

        $bankFavorites = FavoriteBeneficiary::where('user_id', $user->id)
            ->whereNotNull('beneficiary_id')
            ->with('beneficiary')
            ->get()
            ->filter(fn ($f) => $f->beneficiary !== null)
            ->values()
            ->map(fn ($f) => [
                'favorite_id' => $f->id,
                'account_name' => $f->beneficiary->account_name,
                'account_number' => $f->beneficiary->account_number,
                'bank_name' => $f->beneficiary->bank_name,
                'bank_code' => $f->beneficiary->bank_code,
            ]);

        $userFavorites = FavoriteBeneficiary::where('user_id', $user->id)
            ->whereNotNull('favorite_user_id')
            ->with('favoriteUser')
            ->get()
            ->filter(fn ($f) => $f->favoriteUser !== null)
            ->values()
            ->map(fn ($f) => [
                'favorite_id' => $f->id,
                'username' => $f->favoriteUser->username,
                'display_name' => trim(($f->favoriteUser->first_name ?? '') . ' ' . ($f->favoriteUser->last_name ?? '')) ?: $f->favoriteUser->username,
            ]);

        return response()->json([
            'bank_favorites' => $bankFavorites,
            'user_favorites' => $userFavorites,
        ]);
    }

    public function addBankFavorite(Request $request)
    {
        $data = $request->validate([
            'account_number' => ['required', 'digits:10'],
            'bank_code' => ['required', 'string', 'max:20'],
        ]);

        // Only beneficiaries this user has actually paid can be favourited.
        $beneficiary = Beneficiary::where('user_id', $request->user()->id)
            ->where('account_number', $data['account_number'])
            ->where('bank_code', $data['bank_code'])
            ->firstOrFail();

        $favorite = FavoriteBeneficiary::firstOrCreate([
            'user_id' => $request->user()->id,
            'beneficiary_id' => $beneficiary->id,
        ]);

        return response()->json(['message' => 'Added to favorites.', 'favorite_id' => $favorite->id]);
    }

    public function addUserFavorite(Request $request)
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:50']]);

        $favoriteUser = User::where('username', $data['username'])->first();

        // Same generic message whether the user doesn't exist or is yourself.
        if (!$favoriteUser || $favoriteUser->id === $request->user()->id) {
            throw ValidationException::withMessages(['username' => ['This user cannot be added to favorites.']]);
        }

        $favorite = FavoriteBeneficiary::firstOrCreate([
            'user_id' => $request->user()->id,
            'favorite_user_id' => $favoriteUser->id,
        ]);

        return response()->json(['message' => 'Added to favorites.', 'favorite_id' => $favorite->id]);
    }

    public function removeFavorite(Request $request, $favoriteId)
    {
        // Scoped to the logged-in user: another user's favourite can't be deleted.
        FavoriteBeneficiary::where('user_id', $request->user()->id)
            ->where('id', $favoriteId)
            ->delete();

        return response()->json(['message' => 'Removed from favorites.']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function orderResponse(TransferOrder $order, User $user, string $successMessage)
    {
        $charges = [
            'amount' => (float) $order->amount,
            'vfd_charge' => (float) $order->vfd_charge,
            'stamp_duty' => (float) $order->stamp_duty,
            'securevest_fee' => (float) $order->securevest_fee,
            'total_charges' => (float) $order->fee_total,
            'total_debited' => (float) $order->total,
        ];

        $base = [
            'reference' => $order->reference,
            'charges' => $charges,
            'transaction' => $order->transaction_id ? Transaction::find($order->transaction_id) : null,
            'new_balance' => $user->fresh()->ngn_balance,
        ];

        return match ($order->status) {
            TransferOrder::SUCCESSFUL => response()->json(['message' => $successMessage, 'status' => 'successful'] + $base),

            TransferOrder::FAILED => response()->json([
                'message' => 'The transfer did not go through, so the full ₦' . number_format((float) $order->total, 2) . ' has been returned to your wallet.',
                'status' => 'failed',
            ] + $base, 422),

            default => response()->json([
                'message' => 'Your transfer is processing. We will update you as soon as the bank confirms.',
                'status' => 'processing',
            ] + $base, 202),
        };
    }

    /**
     * Transaction PIN check with lockout, shared by send() and sendToUser().
     * Same pattern as PinController::verify().
     */
    private function assertValidPin(User $user, string $pin): void
    {
        $lockoutKey = "pin_lockout_until_{$user->id}";
        $attemptsKey = "pin_attempts_{$user->id}";

        // The lockout expiry is stored as a plain Unix timestamp (int), never
        // a Carbon object: the cache is configured not to unserialize objects.
        $lockedUntil = (int) cache()->get($lockoutKey, 0);

        if ($lockedUntil > now()->getTimestamp()) {
            $secondsLeft = $lockedUntil - now()->getTimestamp();
            throw ValidationException::withMessages(['pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."]]);
        }

        if (!$user->pin || !Hash::check($pin, $user->pin)) {
            $attempts = cache()->increment($attemptsKey);
            cache()->put($attemptsKey, $attempts, now()->addMinutes(self::PIN_LOCKOUT_MINUTES));

            if ($attempts >= self::PIN_MAX_ATTEMPTS) {
                cache()->put(
                    $lockoutKey,
                    now()->addMinutes(self::PIN_LOCKOUT_MINUTES)->getTimestamp(),
                    now()->addMinutes(self::PIN_LOCKOUT_MINUTES),
                );
                cache()->forget($attemptsKey);

                ActivityLogger::log(
                    userId: $user->id,
                    action: 'pin_locked_out',
                    description: 'Transaction PIN locked after too many failed attempts.',
                    request: request(),
                    subject: $user,
                );

                throw ValidationException::withMessages(['pin' => ['Too many attempts. Please try again in ' . self::PIN_LOCKOUT_MINUTES . ' minutes.']]);
            }

            $remaining = self::PIN_MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages(['pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.']]);
        }

        cache()->forget($attemptsKey);
        cache()->forget($lockoutKey);
    }
}