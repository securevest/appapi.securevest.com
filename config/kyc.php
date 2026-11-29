<?php

return [

    // Daily send limit per KYC tier, in Naira. Must match what VFD allows
    // on the account (VFD Tier 3 = N1,000,000).
    'daily_limits' => [
        0 => 0,
        1 => 50000,
        2 => 200000,
        3 => 1000000,
    ],

    // VFD's documented rule: "live" when probability > 0.5.
    'liveness_threshold' => (float) env('KYC_LIVENESS_THRESHOLD', 0.5),

    // Minimum similarity (0-100) between the name the customer types and the BVN record.
    'name_match_threshold' => (float) env('KYC_NAME_MATCH_THRESHOLD', 80),

    // Paid VFD calls: cap selfie attempts per customer per hour.
    'selfie_attempts_per_hour' => (int) env('KYC_SELFIE_ATTEMPTS_PER_HOUR', 5),

    // How long the BVN step stays valid before the selfie must be taken.
    'pending_minutes' => 30,

    // Shown to customers so they can fund their account from any bank app.
    'vfd_bank_name' => 'VFD Microfinance Bank',
    'vfd_nip_code' => '090110',

];