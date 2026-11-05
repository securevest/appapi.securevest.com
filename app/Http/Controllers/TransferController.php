<?php

namespace App\Http\Controllers;

use App\Http\Requests\Transfer\ResolveAccountRequest;
use App\Http\Requests\Transfer\SendToUserRequest;
use App\Http\Requests\Transfer\SendTransferRequest;
use App\Models\Beneficiary;
use App\Models\FavoriteBeneficiary;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\NigerianBankService;
use App\Services\TierLimitService;
use App\Services\TransactionHashService;
use App\Services\TransferSimulatorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Security changes in this version:
 *
 *  - send() and sendToUser(): user rows are locked (SELECT ... FOR UPDATE)
 *    inside the DB transaction, and balance + tier limits are checked AFTER
 *    the lock against fresh values. Fixes the race condition where parallel
 *    requests could both pass the balance check and double-spend.
 *  - sendToUser() locks sender and recipient in a fixed order (by id) to
 *    avoid deadlocks, and enforces the recipient's tier max balance.
 *  - send() reverses a failed rail transfer by ADDING the amount back under a
 *    lock, instead of overwriting the balance with a stale value.
 *  - sendToUser() no longer crashes (500) when the username doesn't exist.
 *  - Money math uses bcmath strings instead of floats.
 *  - Duplicated PIN-check code moved into assertValidPin().
 *  - recentUserRecipients() bounded so it can't load a user's whole history.
 */
class TransferController extends Controller
{
    private const PIN_MAX_ATTEMPTS = 5;
    private const PIN_LOCKOUT_MINUTES = 15;

    public function __construct(
        private TransferSimulatorService $simulator,
        private TierLimitService $tierLimits,
    ) {}

    public function banks()
    {
        return response()->json(['banks' => NigerianBankService::all()]);
    }

    public function resolveAccount(ResolveAccountRequest $request)
    {
        $data = $request->validated();
        $bank = NigerianBankService::findByCode($data['bank_code']);

        if (!$bank) {
            throw ValidationException::withMessages([
                'bank_code' => ['Unknown bank selected.'],
            ]);
        }

        $result = $this->simulator->resolveAccountName($data['account_number'], $data['bank_code']);

        if (!$result['success']) {
            throw ValidationException::withMessages([
                'account_number' => [$result['error']],
            ]);
        }

        return response()->json([
            'account_name' => $result['account_name'],
            'bank_name' => $bank['name'],
        ]);
    }

    public function recentBeneficiaries(Request $request)
    {
        $beneficiaries = $request->user()->beneficiaries()
            ->orderByDesc('last_used_at')
            ->limit(10)
            ->get();

        return response()->json(['beneficiaries' => $beneficiaries]);
    }

    /**
     * External bank transfer.
     */
    public function send(SendTransferRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        // Tier gate — sending money requires at least Tier 1 (NIN verified,
        // which is also when virtual accounts get created per current design).
        if ($user->tier < 1) {
            throw ValidationException::withMessages([
                'amount' => ['Please verify your identity before sending money.'],
            ]);
        }

        $this->assertValidPin($user, (string) $data['pin']);

        $amount = $this->money($data['amount']);
        $fee = $this->money($this->calculateFee((float) $amount));
        $totalAmount = bcadd($amount, $fee, 2);

        $transferCategory = TransactionCategory::where('slug', 'transfer')->first();

        $result = DB::transaction(function () use ($user, $data, $amount, $fee, $totalAmount, $transferCategory, $request) {
            // Lock this user's row until commit. Any concurrent money request
            // for the same user waits here and then sees the debited balance.
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            // Limits and balance are checked against the locked, fresh row.
            $this->tierLimits->assertWithinLimit($lockedUser, (float) $amount);

            if (bccomp($this->money($lockedUser->ngn_balance), $totalAmount, 2) < 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Insufficient balance.'],
                ]);
            }

            $beneficiary = Beneficiary::updateOrCreate(
                [
                    'user_id' => $lockedUser->id,
                    'account_number' => $data['account_number'],
                    'bank_code' => $data['bank_code'],
                ],
                [
                    'account_name' => $data['account_name'],
                    'bank_name' => $data['bank_name'],
                    'last_used_at' => now(),
                ]
            );

            $balanceBefore = $this->money($lockedUser->ngn_balance);
            $balanceAfter = bcsub($balanceBefore, $totalAmount, 2);

            // Debit immediately, then call the rail outside the transaction.
            // If the rail call fails, the debit is reversed below.
            $lockedUser->forceFill(['ngn_balance' => $balanceAfter])->save();

            $transaction = Transaction::create([
                'reference' => 'TXN-' . strtoupper(str()->random(12)),
                'user_id' => $lockedUser->id,
                'transaction_category_id' => $transferCategory?->id,
                'beneficiary_id' => $beneficiary->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => $fee,
                'total_amount' => $totalAmount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $lockedUser->usd_balance,
                'usd_balance_after' => $lockedUser->usd_balance,
                'status' => 'pending',
                'initiated_at' => now(),
                'provider' => 'simulated_transfer_rail',
                'narration' => $data['narration'] ?? "Transfer to {$data['account_name']}",
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($transaction);

            return ['transaction' => $transaction, 'beneficiary' => $beneficiary];
        });

        // Network call happens OUTSIDE the DB transaction so the row lock is
        // never held while waiting on the bank rail.
        $transferResult = $this->simulator->sendTransfer($data);

        if (!$transferResult['success']) {
            // Reverse the debit — add the money back under a lock rather than
            // overwriting the balance with a stale "before" value.
            DB::transaction(function () use ($user, $totalAmount, $result, $transferResult) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $lockedUser->forceFill([
                    'ngn_balance' => bcadd($this->money($lockedUser->ngn_balance), $totalAmount, 2),
                ])->save();

                $result['transaction']->update([
                    'status' => 'failed',
                    'failure_reason' => $transferResult['error'],
                    'completed_at' => now(),
                ]);
            });

            ActivityLogger::log(
                userId: $user->id,
                action: 'transfer_failed',
                description: $transferResult['error'],
                request: $request,
                subject: $result['transaction'],
            );

            throw ValidationException::withMessages([
                'amount' => [$transferResult['error']],
            ]);
        }

        $result['transaction']->update([
            'status' => 'successful',
            'provider_reference' => $transferResult['provider_reference'],
            'completed_at' => now(),
        ]);

        ActivityLogger::log(
            userId: $user->id,
            action: 'transfer_successful',
            description: "Transferred ₦{$amount} to {$data['account_name']} ({$data['bank_name']})",
            request: $request,
            subject: $result['transaction'],
        );

        return response()->json([
            'message' => 'Transfer successful.',
            'transaction' => $result['transaction']->fresh(),
            'new_balance' => $user->fresh()->ngn_balance,
        ]);
    }

    /**
     * In-app wallet-to-wallet transfer.
     */
    public function sendToUser(SendToUserRequest $request)
    {
        $sender = $request->user();
        $data = $request->validated();

        $recipient = User::where('username', $data['username'])->first();

        if (!$recipient) {
            throw ValidationException::withMessages([
                'username' => ['No SecureVest user found with this username.'],
            ]);
        }

        if ($recipient->id === $sender->id) {
            throw ValidationException::withMessages([
                'username' => ['You cannot send money to yourself.'],
            ]);
        }

        // Recipient must be at least Tier 1 to receive money at all.
        if ($recipient->tier < 1) {
            throw ValidationException::withMessages([
                'username' => ['This user has not verified their identity and cannot receive money yet.'],
            ]);
        }

        if ($sender->tier < 1) {
            throw ValidationException::withMessages([
                'amount' => ['Please verify your identity before sending money.'],
            ]);
        }

        $this->assertValidPin($sender, (string) $data['pin']);

        $amount = $this->money($data['amount']);
        // In-app transfers are free — no rail fee, since no external bank is involved.
        $fee = '0.00';
        $totalAmount = bcadd($amount, $fee, 2);

        $transferCategory = TransactionCategory::where('slug', 'transfer')->first();

        $result = DB::transaction(function () use ($sender, $recipient, $amount, $fee, $totalAmount, $transferCategory, $data, $request) {
            // Lock BOTH rows, always in ascending id order, so two users
            // sending to each other at the same time can't deadlock.
            $locked = User::whereIn('id', [$sender->id, $recipient->id])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedSender = $locked->get($sender->id);
            $lockedRecipient = $locked->get($recipient->id);

            if (!$lockedSender || !$lockedRecipient) {
                throw ValidationException::withMessages([
                    'username' => ['This transfer could not be completed.'],
                ]);
            }

            // Limits and balances checked against locked, fresh rows.
            $this->tierLimits->assertWithinLimit($lockedSender, (float) $amount);

            if (bccomp($this->money($lockedSender->ngn_balance), $totalAmount, 2) < 0) {
                throw ValidationException::withMessages([
                    'amount' => ['Insufficient balance.'],
                ]);
            }

            $senderBalanceBefore = $this->money($lockedSender->ngn_balance);
            $senderBalanceAfter = bcsub($senderBalanceBefore, $totalAmount, 2);

            $recipientBalanceBefore = $this->money($lockedRecipient->ngn_balance);
            $recipientBalanceAfter = bcadd($recipientBalanceBefore, $amount, 2);

            // Enforce the recipient's tier maximum balance (null = no cap).
            $recipientMax = $this->tierLimits->maxBalanceFor($lockedRecipient);
            if ($recipientMax !== null && bccomp($recipientBalanceAfter, $this->money($recipientMax), 2) > 0) {
                throw ValidationException::withMessages([
                    'amount' => ['The recipient cannot receive this amount at their current account level.'],
                ]);
            }

            $lockedSender->forceFill(['ngn_balance' => $senderBalanceAfter])->save();
            $lockedRecipient->forceFill(['ngn_balance' => $recipientBalanceAfter])->save();

            $reference = 'TXN-' . strtoupper(str()->random(12));

            $debitTxn = Transaction::create([
                'reference' => $reference . '-D',
                'user_id' => $lockedSender->id,
                'transaction_category_id' => $transferCategory?->id,
                'recipient_user_id' => $lockedRecipient->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => $fee,
                'total_amount' => $totalAmount,
                'ngn_balance_before' => $senderBalanceBefore,
                'ngn_balance_after' => $senderBalanceAfter,
                'usd_balance_before' => $lockedSender->usd_balance,
                'usd_balance_after' => $lockedSender->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => $data['narration'] ?? "Transfer to @{$lockedRecipient->username}",
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($debitTxn);

            $creditTxn = Transaction::create([
                'reference' => $reference . '-C',
                'user_id' => $lockedRecipient->id,
                'transaction_category_id' => $transferCategory?->id,
                'type' => 'credit',
                'sender_user_id' => $lockedSender->id,
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => '0.00',
                'total_amount' => $amount,
                'ngn_balance_before' => $recipientBalanceBefore,
                'ngn_balance_after' => $recipientBalanceAfter,
                'usd_balance_before' => $lockedRecipient->usd_balance,
                'usd_balance_after' => $lockedRecipient->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Received from @{$lockedSender->username}",
            ]);

            app(TransactionHashService::class)->chainAndSave($creditTxn);

            return ['debit' => $debitTxn, 'credit' => $creditTxn];
        });

        ActivityLogger::log(
            userId: $sender->id,
            action: 'user_transfer_sent',
            description: "Sent ₦{$amount} to @{$recipient->username}",
            request: $request,
            subject: $result['debit'],
        );

        ActivityLogger::log(
            userId: $recipient->id,
            action: 'user_transfer_received',
            description: "Received ₦{$amount} from @{$sender->username}",
            subject: $result['credit'],
        );

        return response()->json([
            'message' => "₦{$amount} sent to @{$recipient->username}.",
            'transaction' => $result['debit']->fresh(),
            'new_balance' => $sender->fresh()->ngn_balance,
        ]);
    }

    /**
     * Lets the sending UI look up a username before confirming — mirrors
     * resolveAccount() for external transfers, so the Flutter screen can
     * show "Sending to [Full Name] (@username)" before the user confirms.
     *
     * Rate-limit this route (see routes/api.php) — it can be used to check
     * whether usernames exist.
     */
    public function resolveUser(Request $request)
    {
        $user = $request->user();

        $request->validate(['username' => ['required', 'string', 'max:50']]);

        $recipient = User::where('username', $request->input('username'))->first();

        if (!$recipient) {
            throw ValidationException::withMessages([
                'username' => ['No SecureVest user found with this username.'],
            ]);
        }

        if ($recipient->id === $user->id) {
            throw ValidationException::withMessages([
                'username' => ['You cannot send money to yourself.'],
            ]);
        }

        if ($recipient->tier < 1) {
            throw ValidationException::withMessages([
                'username' => ['This user has not verified their identity and cannot receive money yet.'],
            ]);
        }

        return response()->json([
            'username' => $recipient->username,
            'display_name' => trim(($recipient->first_name ?? '') . ' ' . ($recipient->last_name ?? '')) ?: $recipient->username,
        ]);
    }

    public function limits(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'tier' => $user->tier,
            'daily_limit' => $this->tierLimits->dailyLimitFor($user),
            'spent_today' => $this->tierLimits->amountSpentToday($user),
            'remaining_today' => $this->tierLimits->remainingDailyLimit($user),
            'max_balance' => $this->tierLimits->maxBalanceFor($user),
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
            throw ValidationException::withMessages([
                'username' => ['This user cannot be added to favorites.'],
            ]);
        }

        $favorite = FavoriteBeneficiary::firstOrCreate([
            'user_id' => $request->user()->id,
            'favorite_user_id' => $favoriteUser->id,
        ]);

        return response()->json(['message' => 'Added to favorites.', 'favorite_id' => $favorite->id]);
    }

    public function removeFavorite(Request $request, $favoriteId)
    {
        // Scoped to the logged-in user — another user's favourite can't be deleted.
        FavoriteBeneficiary::where('user_id', $request->user()->id)
            ->where('id', $favoriteId)
            ->delete();

        return response()->json(['message' => 'Removed from favorites.']);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Transaction PIN check with lockout — shared by send() and sendToUser().
     * Same pattern as PinController::verify().
     */
    private function assertValidPin(User $user, string $pin): void
    {
        $lockoutKey = "pin_lockout_until_{$user->id}";
        $attemptsKey = "pin_attempts_{$user->id}";

        // The lockout expiry is stored as a plain Unix timestamp (int), never
        // a Carbon object: the cache is configured not to unserialize objects,
        // so a stored Carbon comes back as __PHP_Incomplete_Class.
        $lockedUntil = (int) cache()->get($lockoutKey, 0);

        if ($lockedUntil > now()->getTimestamp()) {
            $secondsLeft = $lockedUntil - now()->getTimestamp();
            throw ValidationException::withMessages([
                'pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."],
            ]);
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

                throw ValidationException::withMessages([
                    'pin' => ['Too many attempts. Please try again in ' . self::PIN_LOCKOUT_MINUTES . ' minutes.'],
                ]);
            }

            $remaining = self::PIN_MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.'],
            ]);
        }

        cache()->forget($attemptsKey);
        cache()->forget($lockoutKey);
    }

    /**
     * Normalise any numeric value to a 2-decimal string for bcmath.
     */
    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function calculateFee(float $amount): float
    {
        // Simple flat-tier fee structure — adjust to match your real
        // pricing once decided. This is a reasonable placeholder.
        if ($amount <= 5000) return 10.00;
        if ($amount <= 50000) return 25.00;
        return 50.00;
    }
}