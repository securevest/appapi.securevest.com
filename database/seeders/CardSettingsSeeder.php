<?php

namespace Database\Seeders;

use App\Models\CardSetting;
use Illuminate\Database\Seeder;

class CardSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            ['key' => 'virtual_ngn_fee', 'value' => '50.0', 'description' => 'Virtual NGN (Verve) card issuance fee'],
            ['key' => 'virtual_usd_fee', 'value' => '2.0', 'description' => 'Virtual USD (Visa) card issuance fee'],
            ['key' => 'physical_ngn_fee', 'value' => '100.0', 'description' => 'Physical NGN (Verve) card issuance fee'],
            ['key' => 'usd_ngn_rate', 'value' => '1650.0', 'description' => 'NGN per 1 USD, used for USD card top-ups'],
        ];

        foreach ($settings as $setting) {
            CardSetting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}