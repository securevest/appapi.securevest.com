<?php

namespace App\Http\Controllers;

use App\Http\Requests\Transfer\ResolveAccountRequest;
use App\Http\Requests\Transfer\SendToUserRequest;
use App\Http\Requests\Transfer\SendTransferRequest;
use App\Models\Beneficiary;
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

        $this->tierLimits->assertWithinLimit($user, (float) $data['amount']);

        // PIN check — same lockout pattern as PinController::verify().
        $lockoutKey = "pin_lockout_until_{$user->id}";
        $lockedUntil = cache()->get($lockoutKey);

        if ($lockedUntil && now()->lessThan($lockedUntil)) {
            $secondsLeft = now()->diffInSeconds($lockedUntil);
            throw ValidationException::withMessages([
                'pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."],
            ]);
        }

        if (!$user->pin || !Hash::check($data['pin'], $user->pin)) {
            $attemptsKey = "pin_attempts_{$user->id}";
            $attempts = cache()->increment($attemptsKey);
            cache()->put($attemptsKey, $attempts, now()->addMinutes(self::PIN_LOCKOUT_MINUTES));

            if ($attempts >= self::PIN_MAX_ATTEMPTS) {
                cache()->put($lockoutKey, now()->addMinutes(self::PIN_LOCKOUT_MINUTES), now()->addMinutes(self::PIN_LOCKOUT_MINUTES));
                cache()->forget($attemptsKey);
                throw ValidationException::withMessages([
                    'pin' => ['Too many attempts. Please try again in ' . self::PIN_LOCKOUT_MINUTES . ' minutes.'],
                ]);
            }

            $remaining = self::PIN_MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.'],
            ]);
        }

        cache()->forget("pin_attempts_{$user->id}");
        cache()->forget($lockoutKey);

        $amount = (float) $data['amount'];
        $fee = $this->calculateFee($amount);
        $totalAmount = $amount + $fee;

        if ($user->ngn_balance < $totalAmount) {
            throw ValidationException::withMessages([
                'amount' => ['Insufficient balance.'],
            ]);
        }

        $transferCategory = TransactionCategory::where('slug', 'transfer')->first();

        $result = DB::transaction(function () use ($user, $data, $amount, $fee, $totalAmount, $transferCategory, $request) {
            $beneficiary = Beneficiary::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'account_number' => $data['account_number'],
                    'bank_code' => $data['bank_code'],
                ],
                [
                    'account_name' => $data['account_name'],
                    'bank_name' => $data['bank_name'],
                    'last_used_at' => now(),
                ]
            );

            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore - $totalAmount;

            // Debit immediately, then attempt the actual (simulated) transfer.
            // If the rail call fails, we reverse the debit below.
            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $transaction = Transaction::create([
                'reference' => 'TXN-' . strtoupper(str()->random(12)),
                'user_id' => $user->id,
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
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'pending',
                'initiated_at' => now(),
                'provider' => 'simulated_transfer_rail',
                'narration' => $data['narration'] ?? "Transfer to {$data['account_name']}",
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($transaction);

            return ['transaction' => $transaction, 'beneficiary' => $beneficiary, 'balanceBefore' => $balanceBefore];
        });

        $transferResult = $this->simulator->sendTransfer($data);

        if (!$transferResult['success']) {
            // Reverse the debit — the rail call failed, funds never left.
            $user->forceFill(['ngn_balance' => $result['balanceBefore']])->save();

            $result['transaction']->update([
                'status' => 'failed',
                'failure_reason' => $transferResult['error'],
                'completed_at' => now(),
            ]);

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

    public function sendToUser(SendToUserRequest $request)
    {

        $sender = $request->user();
        $data = $request->validated();

        $recipient = User::where('username', $data['username'])->first();

        if ($recipient->id === $sender->id) {
            throw ValidationException::withMessages([
                'username' => ['You cannot send money to yourself.'],
            ]);
        }

        // NEW — recipient must be at least Tier 1 to receive money at all.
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

        $this->tierLimits->assertWithinLimit($sender, (float) $data['amount']);

        // PIN check — identical pattern to send()
        $lockoutKey = "pin_lockout_until_{$sender->id}";
        $lockedUntil = cache()->get($lockoutKey);

        if ($lockedUntil && now()->lessThan($lockedUntil)) {
            $secondsLeft = now()->diffInSeconds($lockedUntil);
            throw ValidationException::withMessages([
                'pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."],
            ]);
        }

        if (!$sender->pin || !Hash::check($data['pin'], $sender->pin)) {
            $attemptsKey = "pin_attempts_{$sender->id}";
            $attempts = cache()->increment($attemptsKey);
            cache()->put($attemptsKey, $attempts, now()->addMinutes(self::PIN_LOCKOUT_MINUTES));

            if ($attempts >= self::PIN_MAX_ATTEMPTS) {
                cache()->put($lockoutKey, now()->addMinutes(self::PIN_LOCKOUT_MINUTES), now()->addMinutes(self::PIN_LOCKOUT_MINUTES));
                cache()->forget($attemptsKey);
                throw ValidationException::withMessages([
                    'pin' => ['Too many attempts. Please try again in ' . self::PIN_LOCKOUT_MINUTES . ' minutes.'],
                ]);
            }

            $remaining = self::PIN_MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.'],
            ]);
        }

        cache()->forget("pin_attempts_{$sender->id}");
        cache()->forget($lockoutKey);

        $amount = (float) $data['amount'];
        // In-app transfers are free — no rail fee, since no external bank is involved.
        $fee = 0.00;
        $totalAmount = $amount + $fee;

        if ($sender->ngn_balance < $totalAmount) {
            throw ValidationException::withMessages([
                'amount' => ['Insufficient balance.'],
            ]);
        }

        $transferCategory = TransactionCategory::where('slug', 'transfer')->first();

        $result = DB::transaction(function () use ($sender, $recipient, $amount, $fee, $totalAmount, $transferCategory, $data, $request) {
            $senderBalanceBefore = $sender->ngn_balance;
            $senderBalanceAfter = $senderBalanceBefore - $totalAmount;
            $sender->forceFill(['ngn_balance' => $senderBalanceAfter])->save();

            $recipientBalanceBefore = $recipient->ngn_balance;
            $recipientBalanceAfter = $recipientBalanceBefore + $amount;
            $recipient->forceFill(['ngn_balance' => $recipientBalanceAfter])->save();

            $reference = 'TXN-' . strtoupper(str()->random(12));

            $debitTxn = Transaction::create([
                'reference' => $reference . '-D',
                'user_id' => $sender->id,
                'transaction_category_id' => $transferCategory?->id,
                'recipient_user_id' => $recipient->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => $fee,
                'total_amount' => $totalAmount,
                'ngn_balance_before' => $senderBalanceBefore,
                'ngn_balance_after' => $senderBalanceAfter,
                'usd_balance_before' => $sender->usd_balance,
                'usd_balance_after' => $sender->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => $data['narration'] ?? "Transfer to @{$recipient->username}",
                'ip_address' => $request->ip(),
            ]);

            app(TransactionHashService::class)->chainAndSave($debitTxn);

            $creditTxn = Transaction::create([
                'reference' => $reference . '-C',
                'user_id' => $recipient->id,
                'transaction_category_id' => $transferCategory?->id,
                'type' => 'credit',
                'sender_user_id' => $sender->id,
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $recipientBalanceBefore,
                'ngn_balance_after' => $recipientBalanceAfter,
                'usd_balance_before' => $recipient->usd_balance,
                'usd_balance_after' => $recipient->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Received from @{$sender->username}",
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
     */
    public function resolveUser(Request $request)
    {

        $user = $request->user();

        $request->validate(['username' => ['required', 'string']]);

        $recipient = User::where('username', $request->input('username'))->first();

        if (!$recipient) {
            throw ValidationException::withMessages([
                'username' => ['No SecureVest user found with this username.'],
            ]);
        }

        if ($recipient->tier < 1) {
            throw ValidationException::withMessages([
                'username' => ['This user has not verified their identity and cannot receive money yet.'],
            ]);
        }

        if($recipient->username == $user->username){
            throw ValidationException::withMessages([
                'username' => ['You cannot send money to yourself.'],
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

    private function calculateFee(float $amount): float
    {
        // Simple flat-tier fee structure — adjust to match your real
        // pricing once decided. This is a reasonable placeholder.
        if ($amount <= 5000) return 10.00;
        if ($amount <= 50000) return 25.00;
        return 50.00;
    }


    public function recentUserRecipients(Request $request)
    {
        $recipients = Transaction::where('user_id', $request->user()->id)
            ->whereNotNull('recipient_user_id')
            ->where('type', 'debit')
            ->with('recipientUser')
            ->orderByDesc('id')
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

        $bankFavorites = \App\Models\FavoriteBeneficiary::where('user_id', $user->id)
            ->whereNotNull('beneficiary_id')
            ->with('beneficiary')
            ->get()
            ->map(fn ($f) => [
                'favorite_id' => $f->id,
                'account_name' => $f->beneficiary->account_name,
                'account_number' => $f->beneficiary->account_number,
                'bank_name' => $f->beneficiary->bank_name,
                'bank_code' => $f->beneficiary->bank_code,
            ]);

        $userFavorites = \App\Models\FavoriteBeneficiary::where('user_id', $user->id)
            ->whereNotNull('favorite_user_id')
            ->with('favoriteUser')
            ->get()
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
            'bank_code' => ['required', 'string'],
        ]);

        $beneficiary = \App\Models\Beneficiary::where('user_id', $request->user()->id)
            ->where('account_number', $data['account_number'])
            ->where('bank_code', $data['bank_code'])
            ->firstOrFail();

        $favorite = \App\Models\FavoriteBeneficiary::firstOrCreate([
            'user_id' => $request->user()->id,
            'beneficiary_id' => $beneficiary->id,
        ]);

        return response()->json(['message' => 'Added to favorites.', 'favorite_id' => $favorite->id]);
    }

    public function addUserFavorite(Request $request)
    {
        $data = $request->validate(['username' => ['required', 'string', 'exists:users,username']]);

        $favoriteUser = \App\Models\User::where('username', $data['username'])->firstOrFail();

        $favorite = \App\Models\FavoriteBeneficiary::firstOrCreate([
            'user_id' => $request->user()->id,
            'favorite_user_id' => $favoriteUser->id,
        ]);

        return response()->json(['message' => 'Added to favorites.', 'favorite_id' => $favorite->id]);
    }

    public function removeFavorite(Request $request, $favoriteId)
    {
        \App\Models\FavoriteBeneficiary::where('user_id', $request->user()->id)
            ->where('id', $favoriteId)
            ->delete();

        return response()->json(['message' => 'Removed from favorites.']);
    }


    
}