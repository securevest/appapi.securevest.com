<?php

namespace App\Services;

use App\Models\AccountStatusLog;
use App\Models\AmlAlert;
use App\Models\Device;
use App\Models\SecurityEvent;
use App\Models\Transaction;
use App\Models\User;

/**
 * Calculates a 0–100 AML risk score for a customer from KYC status,
 * account age, AML alerts, account history, devices and volume.
 *
 * Every point added is recorded with a reason in users.risk_factors,
 * so the MLCO can see exactly why a customer is rated as they are.
 */
class CustomerRiskScoringService
{
    /**
     * Scores the customer and saves the result.
     * Returns a new risk_rating_high alert if the rating has just risen to High.
     */
    public function assess(User $user): ?AmlAlert
    {
        $cfg = config('aml.risk');
        $factors = [];

        $add = function (string $code, int $points, string $label) use (&$factors) {
            $factors[] = ['code' => $code, 'points' => $points, 'label' => $label];
        };

        // KYC
        if (!$user->bvn_verified_at) {
            $add('bvn_not_verified', 20, 'BVN not verified');
        }
        if (!$user->nin_verified_at) {
            $add('nin_not_verified', 10, 'NIN not verified');
        }
        if (!$user->address_verified_at) {
            $add('address_not_verified', 5, 'Address not verified');
        }

        // Account age
        if ($user->created_at && $user->created_at->gt(now()->subDays(30))) {
            $add('new_account', 10, 'Account opened in the last 30 days');
        }

        // AML alerts in the last 90 days (excluding dismissed ones and the
        // risk-rating alert itself, so the score can't feed on itself)
        $alerts = AmlAlert::where('user_id', $user->id)
            ->where('rule', '!=', 'risk_rating_high')
            ->where('status', '!=', 'dismissed')
            ->where('created_at', '>=', now()->subDays(90))
            ->get(['severity']);

        $highCount = $alerts->where('severity', 'high')->count();
        $mediumCount = $alerts->where('severity', 'medium')->count();

        if ($highCount > 0) {
            $add('high_alerts', min(60, 30 * $highCount), "{$highCount} high-severity AML alert(s) in 90 days");
        }
        if ($mediumCount > 0) {
            $add('medium_alerts', min(30, 10 * $mediumCount), "{$mediumCount} medium-severity AML alert(s) in 90 days");
        }

        if (AmlAlert::where('user_id', $user->id)->where('status', 'escalated')->exists()) {
            $add('escalated', 40, 'Activity previously escalated to VFD-MFB');
        }

        // Account history
        $recentSuspension = AccountStatusLog::where('user_id', $user->id)
            ->where('status', 'suspended')
            ->where('effective_at', '>=', now()->subDays(180))
            ->exists();

        if ($recentSuspension) {
            $add('recent_suspension', 15, 'Account suspended in the last 180 days');
        }

        // Devices
        $newDeviceLogins = SecurityEvent::where('user_id', $user->id)
            ->where('type', 'new_device_login')
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        if ($newDeviceLogins >= 3) {
            $add('many_new_devices', 10, "{$newDeviceLogins} new-device logins in 30 days");
        }

        $deviceIds = Device::where('user_id', $user->id)->pluck('device_id')->filter()->values();

        if ($deviceIds->isNotEmpty()
            && Device::whereIn('device_id', $deviceIds)->where('user_id', '!=', $user->id)->exists()) {
            $add('shared_device', 15, 'Uses a device also used by another customer');
        }

        // Volume
        $volume = (float) Transaction::where('user_id', $user->id)
            ->where('currency', 'NGN')
            ->where('status', 'successful')
            ->where('created_at', '>=', now()->subDays(30))
            ->sum('amount');

        if ($volume >= $cfg['very_high_volume']) {
            $add('very_high_volume', 20, '30-day volume of ₦' . number_format($volume, 2));
        } elseif ($volume >= $cfg['high_volume']) {
            $add('high_volume', 10, '30-day volume of ₦' . number_format($volume, 2));
        }

        $score = min(100, array_sum(array_column($factors, 'points')));
        $level = match (true) {
            $score >= $cfg['high_from'] => 'high',
            $score >= $cfg['medium_from'] => 'medium',
            default => 'low',
        };

        $previousLevel = $user->risk_level;

        $user->forceFill([
            'risk_score' => $score,
            'risk_level' => $level,
            'risk_factors' => $factors,
            'risk_assessed_at' => now(),
        ])->saveQuietly();

        if ($previousLevel === $level) {
            return null;
        }

        ActivityLogger::log(
            userId: $user->id,
            action: 'risk_level_changed',
            description: 'Risk rating changed from ' . ($previousLevel ?? 'unrated') . " to {$level} (score {$score})",
            metadata: ['from' => $previousLevel, 'to' => $level, 'score' => $score],
        );

        if ($level !== 'high') {
            return null;
        }

        $alert = AmlAlert::firstOrCreate(
            ['user_id' => $user->id, 'rule' => 'risk_rating_high', 'window_key' => 'day:' . now()->format('Y-m-d')],
            [
                'severity' => 'high',
                'summary' => "Customer risk rating rose to High (score {$score})",
                'details' => ['score' => $score, 'previous_level' => $previousLevel, 'factors' => $factors],
                'status' => 'open',
            ],
        );

        return $alert->wasRecentlyCreated ? $alert : null;
    }
}