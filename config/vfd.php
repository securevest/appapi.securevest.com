<?php

/*
 * VFD Microfinance Bank: wallet API.
 * Defaults point at VFD's TEST environment. Production values go in .env only.
 *
 *   VFD_ENABLED=false            master switch: when false, no money is ever moved
 *   VFD_BASE_URL=                https://api-apps.vfdbank.systems/vtech-wallet/api/v2/wallet2 (live)
 *   VFD_ACCESS_TOKEN=
 *   VFD_CORPORATE_ACCOUNT=       SecureVest's corporate account at VFD (savings are held here)
 */

return [

    'enabled' => (bool) env('VFD_ENABLED', false),

    'base_url' => env('VFD_BASE_URL', 'https://api-devapps.vfdbank.systems/vtech-wallet/api/v2/wallet2'),

    // KYC endpoints (BVN, NIN, image match) live on a separate base URL; set in piece 2.
    'kyc_url' => env('VFD_KYC_URL'),

    'access_token' => env('VFD_ACCESS_TOKEN'),

    // VFD's own bank code for transfers between VFD accounts.
    'bank_code' => env('VFD_BANK_CODE', '999999'),

    'corporate_account' => env('VFD_CORPORATE_ACCOUNT'),

    // Hard ceiling on any single movement, whatever the caller asks for.
    'max_move' => (float) env('VFD_MAX_MOVE', 1000000),

    // Inward-credit webhook (piece 3).
    'webhook_secret' => env('VFD_WEBHOOK_SECRET'),
    'webhook_signature_prefix' => env('VFD_WEBHOOK_SIGNATURE_PREFIX'),

    // Who is emailed about transfers still pending after an hour.
    'alert_email' => env('VFD_ALERT_EMAIL', env('ADMIN_ALERT_EMAIL')),

];