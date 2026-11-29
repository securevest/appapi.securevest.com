<?php

/*
 * USD virtual cards through Swychr (AccountPe).
 *
 * Off by default (CARDS_ENABLED=false) until SecureVest has its own Swychr
 * account, prefunded in USD, and VFD has been told about card issuing.
 */
return [
    'enabled' => (bool) env('CARDS_ENABLED', false),

    'swychr' => [
        'base_url' => env('SWYCHR_BASE_URL', 'https://api.accountpe.com/api/card/prod'),
        'email' => env('SWYCHR_EMAIL'),
        'password' => env('SWYCHR_PASSWORD'),
    ],

    // ID documents customers upload for their cardholder profile.
    // Must be a PRIVATE disk that can make temporary URLs (S3).
    'kyc_disk' => env('CARDS_KYC_DISK', 's3'),

    // How long Swychr gets to fetch an uploaded document.
    'kyc_url_minutes' => 30,

    // Our ID types -> the value Swychr expects in id_proof_type.
    // Confirm these against Swychr's documentation before go-live.
    'id_types' => [
        'NIN' => 'NIN',
        'PASSPORT' => 'PASSPORT',
        'DRIVERS_LICENSE' => 'DRIVERS_LICENSE',
    ],

    'max_active_cards' => 2,
];
