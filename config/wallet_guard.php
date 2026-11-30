<?php

/*
| Wallet guard: wallet-versus-VFD checks, automatic freezes and the daily
| corporate account check. Reports go to every active super admin and finance
| admin, plus ADMIN_ALERT_EMAILS and VFD_ALERT_EMAIL if set.
*/

return [

    // Freeze a wallet that holds more than its VFD account when nothing is in flight.
    'auto_freeze' => (bool) env('WALLET_GUARD_AUTO_FREEZE', true),

    // Differences smaller than this (naira) never freeze a wallet.
    'freeze_threshold' => (float) env('WALLET_GUARD_FREEZE_THRESHOLD', 1),

    // The 30-minute check covers customers active in the last this many hours.
    'active_hours' => (int) env('WALLET_GUARD_ACTIVE_HOURS', 48),

    // Corporate account check: alert when it fell by more than this percent since the last check.
    'pool_drop_percent' => (float) env('WALLET_GUARD_POOL_DROP_PERCENT', 20),

    'alert_roles' => ['super_admin', 'finance'],

    // Extra addresses, comma-separated.
    'extra_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_ALERT_EMAILS', ''))))),
];
