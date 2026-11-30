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

    // Minimum similarity (0-100) between the name on the NIN record and the
    // name already confirmed from the BVN.
    'nin_name_match_threshold' => (float) env('KYC_NIN_NAME_MATCH_THRESHOLD', 80),

    // Paid VFD calls: cap selfie attempts per customer per hour.
    'selfie_attempts_per_hour' => (int) env('KYC_SELFIE_ATTEMPTS_PER_HOUR', 5),

    // Paid VFD calls: cap NIN lookups per customer per hour.
    'nin_attempts_per_hour' => (int) env('KYC_NIN_ATTEMPTS_PER_HOUR', 5),

    // How long a passed step stays valid before the next one must be finished.
    'pending_minutes' => 30,

    // ── Tier 3: address + proof, reviewed by compliance ──────────────────
    // Private disk for proof-of-address documents (S3 in production, same
    // bucket setup as card KYC). Files are never public; the dashboard
    // streams them through the API so every view is audited.
    'documents_disk' => env('KYC_DOCUMENTS_DISK', 's3'),
    'address_document_max_kb' => 5120,
    'address_document_max_age_months' => 3,

    'states' => [
        'Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno',
        'Cross River', 'Delta', 'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'FCT', 'Gombe', 'Imo',
        'Jigawa', 'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi', 'Kwara', 'Lagos', 'Nasarawa',
        'Niger', 'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto', 'Taraba',
        'Yobe', 'Zamfara',
    ],

    // Shown to customers so they can fund their account from any bank app.
    'vfd_bank_name' => 'VFD Microfinance Bank',
    'vfd_nip_code' => '090110',

];
