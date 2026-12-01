<?php

namespace App\Console\Commands;

use App\Models\CardActivity;
use App\Models\UserNotification;
use App\Models\VirtualCard;
use App\Services\Cards\SwychrClient;
use App\Services\CustomerNotifier;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Card alerts without a Swychr webhook: asks Swychr for each card's recent
 * transactions, saves the new ones and tells the customer.
 *
 * Only merchant activity is announced (charges, declines, refunds). Top-ups and
 * withdrawals made in the app already have their own messages.
 *
 * The first check of a card saves its history quietly, so nobody gets a flood
 * of old alerts. Cards checked longest ago go first.
 *
 *   php artisan cards:sync-activity             up to 200 cards
 *   php artisan cards:sync-activity --limit=50
 */
class SyncCardActivity extends Command
{
    protected $signature = 'cards:sync-activity {--limit=200}';

    protected $description = 'Pick up dollar card charges, declines and refunds from Swychr and alert customers';

    public function handle(SwychrClient $swychr): int
    {
        if (!config('cards.enabled') || !config('cards.swychr.email')) {
            $this->info('Cards are off; nothing to check.');

            return self::SUCCESS;
        }

        $cards = VirtualCard::whereIn('status', [VirtualCard::ACTIVE, VirtualCard::FROZEN])
            ->orderByRaw('activity_synced_at IS NOT NULL')
            ->orderBy('activity_synced_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $new = 0;
        $failed = 0;

        foreach ($cards as $card) {
            try {
                $new += $this->syncCard($swychr, $card);
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('Card activity sync failed', ['card' => $card->id, 'error' => $e->getMessage()]);
            }
        }

        $this->info("Checked {$cards->count()} cards, {$new} new alerts, {$failed} failed.");

        return self::SUCCESS;
    }

    private function syncCard(SwychrClient $swychr, VirtualCard $card): int
    {
        $result = $swychr->getCardTransactions($card->card_id);

        if (!$result['success']) {
            return 0; // try again next run
        }

        $firstSync = $card->activity_synced_at === null;
        $alerts = 0;
        $latestBalance = null;
        $latestAt = null;

        foreach ($result['transactions'] as $t) {
            if (empty($t['id'])) {
                continue;
            }

            $occurredAt = $this->date($t['created_at'] ?? null);

            if (is_numeric($t['balance_after'] ?? null) && ($latestAt === null || ($occurredAt && $occurredAt->gt($latestAt)))) {
                $latestBalance = (float) $t['balance_after'];
                $latestAt = $occurredAt;
            }

            if (CardActivity::where('virtual_card_id', $card->id)->where('provider_txn_id', (string) $t['id'])->exists()) {
                continue;
            }

            try {
                $activity = CardActivity::create([
                    'virtual_card_id' => $card->id,
                    'user_id' => $card->user_id,
                    'provider_txn_id' => (string) $t['id'],
                    'type' => $t['type'] ? mb_substr((string) $t['type'], 0, 40) : null,
                    'status' => $t['status'] ? mb_substr((string) $t['status'], 0, 40) : null,
                    'amount' => abs((float) ($t['amount'] ?? 0)),
                    'currency' => strtoupper(substr((string) ($t['currency'] ?? 'USD'), 0, 3)),
                    'merchant' => $t['merchant'] ? mb_substr((string) $t['merchant'], 0, 150) : null,
                    'description' => $t['description'] ? mb_substr((string) $t['description'], 0, 255) : null,
                    'occurred_at' => $occurredAt,
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // another run saved it first
            }

            if ($firstSync || empty($activity->merchant)) {
                continue;
            }

            $this->notifyCustomer($card, $activity);
            $alerts++;
        }

        $card->forceFill(array_filter([
            'activity_synced_at' => now(),
            'balance' => $latestBalance,
            'balance_updated_at' => $latestBalance !== null ? now() : null,
        ], fn ($v) => $v !== null))->save();

        return $alerts;
    }

    private function notifyCustomer(VirtualCard $card, CardActivity $a): void
    {
        $amount = '$' . number_format((float) $a->amount, 2);
        $last4 = substr((string) $card->masked_pan, -4) ?: '••••';
        $merchant = $a->merchant;

        [$type, $title, $body] = match ($a->kind()) {
            'declined' => [UserNotification::ACCOUNT, 'Card payment declined', "A {$amount} payment at {$merchant} on your card ending {$last4} was declined."],
            'refund' => [UserNotification::MONEY_IN, 'Card refund', "{$amount} from {$merchant} was refunded to your card ending {$last4}."],
            default => [UserNotification::MONEY_OUT, 'Card charged', "{$amount} at {$merchant} on your card ending {$last4}."],
        };

        CustomerNotifier::send($card->user_id, $type, $title, $body, [
            'card_id' => $card->id,
            'card_activity_id' => $a->id,
        ]);

        $a->forceFill(['notified_at' => now()])->save();
    }

    private function date(mixed $value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
