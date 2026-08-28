<?php

namespace Database\Seeders;

use App\Models\ReferralSetting;
use Illuminate\Database\Seeder;

class ReferralSettingsSeeder extends Seeder
{
    public function run(): void
    {
        ReferralSetting::updateOrCreate(
            ['key' => 'referral_reward_amount'],
            ['value' => '400.0', 'description' => 'NGN reward paid to referrer when referred user completes KYC']
        );
    }
}