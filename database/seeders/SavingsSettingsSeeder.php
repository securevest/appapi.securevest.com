<?php

namespace Database\Seeders;

use App\Models\SavingsSetting;
use Illuminate\Database\Seeder;

class SavingsSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['key' => 'fixed_tier_1_rate', 'value' => '15.0', 'description' => 'Fixed savings rate: 7-60 days (% p.a.)'],
            ['key' => 'fixed_tier_2_rate', 'value' => '16.0', 'description' => 'Fixed savings rate: 61-180 days (% p.a.)'],
            ['key' => 'fixed_tier_3_rate', 'value' => '17.0', 'description' => 'Fixed savings rate: 181-364 days (% p.a.)'],
            ['key' => 'fixed_tier_4_rate', 'value' => '18.0', 'description' => 'Fixed savings rate: 365-1000 days (% p.a.)'],
            ['key' => 'flexi_interest_rate', 'value' => '15.0', 'description' => 'Flexi savings interest rate (% p.a.)'],
            ['key' => 'withholding_tax_rate', 'value' => '10.0', 'description' => 'Withholding tax on interest earned (%)'],
            ['key' => 'fixed_early_withdrawal_penalty_rate', 'value' => '1.5', 'description' => 'Penalty on principal for early Fixed withdrawal (%)'],
            ['key' => 'fixed_min_amount', 'value' => '5000', 'type' => 'integer', 'description' => 'Minimum principal for a Fixed plan (NGN)'],
            ['key' => 'target_min_amount', 'value' => '1000', 'type' => 'integer', 'description' => 'Minimum target amount for a Target plan (NGN)'],
            ['key' => 'flexi_min_amount', 'value' => '100', 'type' => 'integer', 'description' => 'Minimum starting amount for a Flexi plan (NGN)'],
        ];

        foreach ($settings as $setting) {
            SavingsSetting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}