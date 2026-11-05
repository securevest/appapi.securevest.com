<?php

/*
 * CORS — only browsers care about this; the mobile app ignores it.
 *
 * The mobile API (api/*) needs NO cross-origin access, so it gets no CORS
 * headers at all. Only the admin API is opened, and only to the admin
 * dashboard's own domain(s), set in .env:
 *
 *   CORS_ADMIN_ORIGINS=https://admin.securevests.com
 *
 * (comma-separated for more than one; leave empty if there is no web
 * admin dashboard yet — then no CORS headers are sent anywhere).
 *
 * Fixes ZAP alert 10098 Cross-Domain Misconfiguration
 * (Access-Control-Allow-Origin: *).
 */

$adminOrigins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('CORS_ADMIN_ORIGINS', 'https://adminvest.securevests.com'))
)));

return [

    'paths' => $adminOrigins ? ['api/admin/*'] : [],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $adminOrigins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'X-Requested-With'],

    'exposed_headers' => [],

    'max_age' => 600,

    'supports_credentials' => false,

];