<?php

namespace App\Services;

use App\Models\ReferralReward;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReferralRewardService
{
    public function __construct(private ReferralSettingsService $settings) {}

    public function handleKycCompleted(User $referredUser): void
    {
        if (!$referredUser->referred_by) {
            return;
        }

        if (ReferralReward::where('referrer_id', $referredUser->referred_by)
            ->where('referred_user_id', $referredUser->id)
            ->exists()) {
            return;
        }

        $referrer = User::find($referredUser->referred_by);
        if (!$referrer) {
            return;
        }

        if ($this->shareDevice($referrer, $referredUser)) {
            ReferralReward::create([
                'referrer_id' => $referrer->id,
                'referred_user_id' => $referredUser->id,
                'amount' => $this->settings->get('referral_reward_amount', 500.0),
                'status' => 'blocked',
                'block_reason' => 'Referrer and referred user share the same device.',
            ]);

            ActivityLogger::log(
                userId: $referredUser->id,
                action: 'referral_reward_blocked',
                description: "Referral reward blocked — {$referrer->username} and {$referredUser->username} share a device",
            );

            return;
        }

        $this->payReward($referrer, $referredUser);
    }

    private function shareDevice(User $referrer, User $referredUser): bool
    {
        $referrerDeviceIds = $referrer->devices()->pluck('device_id');
        $referredDeviceIds = $referredUser->devices()->pluck('device_id');

        return $referrerDeviceIds->intersect($referredDeviceIds)->isNotEmpty();
    }

    private function payReward(User $referrer, User $referredUser): void
    {
        $amount = $this->settings->get('referral_reward_amount', 500.0);

        DB::transaction(function () use ($referrer, $referredUser, $amount) {
            $lockedReferrer = User::where('id', $referrer->id)->lockForUpdate()->first();
            $balanceBefore = $lockedReferrer->ngn_balance;
            $balanceAfter = $balanceBefore + $amount;
            $lockedReferrer->forceFill(['ngn_balance' => $balanceAfter])->save();

            $category = TransactionCategory::where('slug', 'referral')->first();
            $txn = Transaction::create([
                'reference' => 'REF-' . Str::upper(Str::random(12)),
                'user_id' => $lockedReferrer->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $lockedReferrer->usd_balance,
                'usd_balance_after' => $lockedReferrer->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Referral reward: {$referredUser->username} completed KYC",
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            ReferralReward::create([
                'referrer_id' => $lockedReferrer->id,
                'referred_user_id' => $referredUser->id,
                'amount' => $amount,
                'status' => 'paid',
                'transaction_id' => $txn->id,
                'paid_at' => now(),
            ]);
        });

        ActivityLogger::log(
            userId: $referrer->id,
            action: 'referral_reward_paid',
            description: "Referral reward of ₦{$amount} paid for {$referredUser->username}'s KYC completion",
        );
    }
}