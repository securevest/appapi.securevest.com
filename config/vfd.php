<?php

/*
 * VFD Microfinance Bank: wallet API.
 * Defaults point at VFD's TEST environment. Production values go in .env only.
 *
 *   VFD_ENABLED=false                  master switch: when false, no money is ever moved
 *   VFD_BASE_URL=                      https://api-apps.vfdbank.systems/vtech-wallet/api/v2/wallet2 (live)
 *   VFD_ACCESS_TOKEN=
 *   VFD_CORPORATE_ACCOUNT=             SecureVest's corporate account at VFD (savings are held here)
 *   VFD_WEBHOOK_SECRET=                shared secret VFD sends in X-Signature
 *   VFD_WEBHOOK_SIGNATURE_PREFIX=      the prefix VFD assigns, e.g. "securevest"
 *   VFD_WEBHOOK_ALLOWED_IPS=           optional, comma-separated: only accept notifications from these IPs
 */

return [

    'enabled' => (bool) env('VFD_ENABLED', false),

    'base_url' => env('VFD_BASE_URL', 'https://api-devapps.vfdbank.systems/vtech-wallet/api/v2/wallet2'),

    // KYC endpoints (BVN, NIN, image match) live on a separate base URL.
    'kyc_url' => env('VFD_KYC_URL'),

    'access_token' => env('VFD_ACCESS_TOKEN'),

    // VFD's own bank code for transfers between VFD accounts.
    'bank_code' => env('VFD_BANK_CODE', '999999'),

    'corporate_account' => env('VFD_CORPORATE_ACCOUNT'),

    // Hard ceiling on any single movement, whatever the caller asks for.
    'max_move' => (float) env('VFD_MAX_MOVE', 1000000),

    // Inward-credit webhook. With no secret set, every notification is refused.
    'webhook_secret' => env('VFD_WEBHOOK_SECRET'),
    'webhook_signature_prefix' => env('VFD_WEBHOOK_SIGNATURE_PREFIX'),
    'webhook_allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('VFD_WEBHOOK_ALLOWED_IPS', ''))))),

    // Transaction category used for deposits in the customer's history.
    'deposit_category_slug' => env('VFD_DEPOSIT_CATEGORY_SLUG', 'funding'),

    // Who is emailed about transfers still pending, and deposits still held, after an hour.
    'alert_email' => env('VFD_ALERT_EMAIL', env('ADMIN_ALERT_EMAIL')),

];