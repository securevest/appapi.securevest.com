<?php

namespace App\Services\Cards;

use App\Models\User;
use App\Models\VirtualCard;
use App\Services\ActivityLogger;
use App\Services\CardSettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Cards without money movement: the cardholder profile and its documents,
 * listing cards, showing card details, freeze, unfreeze and close.
 * Creating, funding and withdrawing are in CardMoneyService.
 */
class CardService
{
    /** A balance seen this recently counts as live, so reopening the list doesn't ask Swychr again. */
    private const LIVE_FOR_SECONDS = 20;

    /** Stop asking Swychr after this long while building the list. */
    private const LIST_BUDGET_SECONDS = 8;

    public function __construct(
        private SwychrClient $swychr,
        private CardSettingsService $settings,
    ) {}

    public function ensureEnabled(): void
    {
        if (!config('cards.enabled')) {
            abort(503, 'Virtual cards are not available yet.');
        }
    }

    /** What the customer still has to do before they can get a card. */
    public function kycStatus(User $user): string
    {
        return match (true) {
            (int) $user->tier < 1 || !$user->bvn_verified_at => 'identity_required',
            !empty($user->card_holder_id) => 'complete',
            !$user->card_kyc_uploaded_at || !$user->card_id_image_path || !$user->card_selfie_path => 'documents_required',
            default => 'ready',
        };
    }

    /** Fees and limits the app shows before a customer creates or funds a card. */
    public function pricing(): array
    {
        return [
            'creation_fee_usd' => $this->settings->get('card_creation_fee_usd', 1.0),
            'min_funding_usd' => $this->settings->get('card_min_funding_usd', 2.0),
            'max_funding_usd' => $this->settings->get('card_max_funding_usd', 1000.0),
            'funding_fee_percent' => $this->settings->get('card_funding_fee_percent', 2.0),
            'withdrawal_fee_percent' => $this->settings->get('card_withdrawal_fee_percent', 3.0),
            'max_active_cards' => (int) config('cards.max_active_cards', 2),
        ];
    }

    /**
     * The customer's cards with their balances live from Swychr.
     *
     * Each card gets 'balance_live':
     *   true   balance came from Swychr just now (or in the last 20 seconds)
     *   false  Swychr didn't answer in time: 'balance' is the last one seen,
     *          from 'balance_updated_at'
     * Swychr is asked for at most about 8 seconds in total, so a slow Swychr
     * can't hold up the list.
     */
    public function cardsWithBalances(User $user): array
    {
        $cards = $user->virtualCards()
            ->where('status', '!=', VirtualCard::TERMINATED)
            ->orderByDesc('id')
            ->get();

        $started = microtime(true);

        return $cards->map(function (VirtualCard $card) use ($started) {
            $live = $card->balance_updated_at !== null
                && $card->balance_updated_at->gt(now()->subSeconds(self::LIVE_FOR_SECONDS));

            if (!$live && config('cards.enabled') && microtime(true) - $started < self::LIST_BUDGET_SECONDS) {
                $balance = $this->swychr->getCardBalance($card->card_id);

                if ($balance !== null) {
                    $this->rememberBalance($card, $balance);
                    $live = true;
                }
            }

            return $card->toArray() + ['balance_live' => $live];
        })->values()->all();
    }

    /**
     * Saves the ID document, selfie and billing address for the cardholder
     * profile. Replaces anything uploaded before, until a profile exists.
     */
    public function saveKyc(User $user, array $data, UploadedFile $idImage, UploadedFile $selfie, ?Request $request = null): void
    {
        if (!empty($user->card_holder_id)) {
            throw ValidationException::withMessages(['id_image' => ['Your card profile is already set up.']]);
        }

        $disk = Storage::disk(config('cards.kyc_disk'));
        $folder = "card-kyc/{$user->id}";

        $idPath = $idImage->store($folder, ['disk' => config('cards.kyc_disk'), 'visibility' => 'private']);
        $selfiePath = $selfie->store($folder, ['disk' => config('cards.kyc_disk'), 'visibility' => 'private']);

        if (!$idPath || !$selfiePath) {
            throw ValidationException::withMessages(['id_image' => ['We could not save your documents. Please try again.']]);
        }

        $old = [$user->card_id_image_path, $user->card_selfie_path];

        $user->forceFill([
            'card_id_type' => $data['id_type'],
            'card_id_number' => trim($data['id_number']),
            'card_id_expiry' => $data['id_expiry'] ?? null,
            'card_id_image_path' => $idPath,
            'card_selfie_path' => $selfiePath,
            'card_billing_address' => [
                'address' => trim($data['address']),
                'city' => trim($data['city']),
                'state' => trim($data['state']),
                'postal_code' => trim($data['postal_code']),
            ],
            'card_kyc_uploaded_at' => now(),
        ])->save();

        foreach (array_filter($old) as $path) {
            try {
                $disk->delete($path);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        ActivityLogger::log(
            userId: $user->id,
            action: 'card_kyc_uploaded',
            description: "Card profile documents uploaded ({$data['id_type']})",
            request: $request,
        );
    }

    /**
     * Creates the Swychr cardholder profile from the customer's verified
     * details and uploaded documents. Returns the holder id.
     *
     * @throws ValidationException
     */
    public function ensureCardholder(User $user): string
    {
        if (!empty($user->card_holder_id)) {
            return $user->card_holder_id;
        }

        $status = $this->kycStatus($user);

        if ($status === 'identity_required') {
            throw ValidationException::withMessages(['card' => ['Please verify your identity before getting a card.']]);
        }

        if ($status === 'documents_required') {
            throw ValidationException::withMessages(['card' => ['Please upload your ID and a selfie for your card profile first.']]);
        }

        $missing = array_keys(array_filter([
            'phone number' => empty($user->phone_number),
            'date of birth' => empty($user->date_of_birth),
            'gender' => empty($user->gender),
        ]));

        if ($missing) {
            throw ValidationException::withMessages(['card' => ['Your profile is missing: ' . implode(', ', $missing) . '. Please update it, then try again.']]);
        }

        $disk = Storage::disk(config('cards.kyc_disk'));
        $expires = now()->addMinutes((int) config('cards.kyc_url_minutes', 30));

        try {
            $idUrl = $disk->temporaryUrl($user->card_id_image_path, $expires);
            $selfieUrl = $disk->temporaryUrl($user->card_selfie_path, $expires);
        } catch (\Throwable $e) {
            Log::critical('Cards: cannot make temporary URLs for KYC documents; check CARDS_KYC_DISK', ['error' => $e->getMessage()]);

            throw ValidationException::withMessages(['card' => ['We could not set up your card profile. Please try again later.']]);
        }

        $result = $this->swychr->createCardholder($user, $idUrl, $selfieUrl);

        if (!$result['success']) {
            Log::warning('Cards: cardholder profile was not created', ['user_id' => $user->id, 'message' => $result['message']]);

            throw ValidationException::withMessages(['card' => ['We could not set up your card profile. Please check your details and documents, then try again.']]);
        }

        $user->forceFill([
            'card_holder_id' => $result['holder_id'],
            'card_holder_created_at' => now(),
        ])->save();

        ActivityLogger::log(userId: $user->id, action: 'card_holder_created', description: 'Card profile created with the card provider');

        return $result['holder_id'];
    }

    /** Live card details, including the full number and CVV. Never log or store. */
    public function reveal(VirtualCard $card): array
    {
        if ($card->isTerminated()) {
            throw ValidationException::withMessages(['card' => ['This card is closed.']]);
        }

        $details = $this->swychr->getCardDetails($card->card_id);

        if (!$details['success']) {
            throw ValidationException::withMessages(['card' => ['We could not load your card details. Please try again.']]);
        }

        $this->rememberBalance($card, $details['balance']);

        return [
            'card_number' => $details['card_number'],
            'cvv' => $details['cvv'],
            'expiry' => $details['expiry'] ?? $card->expiry,
            'cardholder' => $details['cardholder'],
            'balance' => $details['balance'],
        ];
    }

    public function transactions(VirtualCard $card): array
    {
        $result = $this->swychr->getCardTransactions($card->card_id);

        if (!$result['success']) {
            throw ValidationException::withMessages(['card' => ['We could not load this card\'s transactions. Please try again.']]);
        }

        return $result['transactions'];
    }

    /** $byAdmin: frozen for suspected fraud; only an admin can unfreeze it then. */
    public function freeze(VirtualCard $card, ?Request $request = null, bool $byAdmin = false): VirtualCard
    {
        if (!$card->isActive()) {
            throw ValidationException::withMessages(['card' => ['Only an active card can be frozen.']]);
        }

        if (!$this->swychr->freezeCard($card->card_id)) {
            throw ValidationException::withMessages(['card' => ['We could not freeze the card. Please try again.']]);
        }

        if ($byAdmin) {
            $card->forceFill(['frozen_by_admin_at' => now()])->save();
        }

        return $this->setStatus($card, VirtualCard::FROZEN, $byAdmin ? 'card_frozen_by_admin' : 'card_frozen', $byAdmin ? 'Card frozen by SecureVest' : 'Card frozen', $request);
    }

    public function unfreeze(VirtualCard $card, ?Request $request = null, bool $byAdmin = false): VirtualCard
    {
        if (!$card->isFrozen()) {
            throw ValidationException::withMessages(['card' => ['This card is not frozen.']]);
        }

        if ($card->frozen_by_admin_at && !$byAdmin) {
            throw ValidationException::withMessages(['card' => ['This card was frozen by SecureVest. Please contact support.']]);
        }

        if (!$this->swychr->unfreezeCard($card->card_id)) {
            throw ValidationException::withMessages(['card' => ['We could not unfreeze the card. Please try again.']]);
        }

        $card->forceFill(['frozen_by_admin_at' => null])->save();

        return $this->setStatus($card, VirtualCard::ACTIVE, $byAdmin ? 'card_unfrozen_by_admin' : 'card_unfrozen', $byAdmin ? 'Card unfrozen by SecureVest' : 'Card unfrozen', $request);
    }

    /** Closing is permanent, so the card must be empty first: money on a closed card is lost. */
    public function terminate(VirtualCard $card, ?Request $request = null): VirtualCard
    {
        if ($card->isTerminated()) {
            throw ValidationException::withMessages(['card' => ['This card is already closed.']]);
        }

        $details = $this->swychr->getCardDetails($card->card_id);

        if (!$details['success'] || $details['balance'] === null) {
            throw ValidationException::withMessages(['card' => ['We could not check your card balance. Please try again.']]);
        }

        $this->rememberBalance($card, $details['balance']);

        if ($details['balance'] >= 0.01) {
            throw ValidationException::withMessages(['card' => [
                'Withdraw the $' . number_format($details['balance'], 2) . ' on this card before closing it.',
            ]]);
        }

        if (!$this->swychr->terminateCard($card->card_id)) {
            throw ValidationException::withMessages(['card' => ['We could not close your card. Please try again.']]);
        }

        $card->forceFill(['terminated_at' => now()])->save();

        return $this->setStatus($card, VirtualCard::TERMINATED, 'card_terminated', 'Card closed', $request);
    }

    public function rememberBalance(VirtualCard $card, ?float $balance): void
    {
        if ($balance !== null) {
            $card->forceFill(['balance' => round($balance, 2), 'balance_updated_at' => now()])->save();
        }
    }

    private function setStatus(VirtualCard $card, string $status, string $action, string $label, ?Request $request): VirtualCard
    {
        DB::transaction(fn () => VirtualCard::whereKey($card->id)->lockForUpdate()->firstOrFail()->forceFill(['status' => $status])->save());

        $card->refresh();

        ActivityLogger::log(
            userId: $card->user_id,
            action: $action,
            description: "{$label}: {$card->card_type} ending " . substr((string) $card->masked_pan, -4),
            request: $request,
            metadata: ['virtual_card_id' => $card->id],
        );

        return $card;
    }
}
