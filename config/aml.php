<?php

/*
 * AML/CFT settings: transaction monitoring thresholds and customer risk scoring.
 * All amounts are in Naira. Override any value in .env without a code change.
 */

return [

    'large_transaction' => (float) env('AML_LARGE_TRANSACTION', 5000000),

    'structuring' => [
        'threshold' => (float) env('AML_STRUCTURING_THRESHOLD', 1000000),
        'band_percent' => (float) env('AML_STRUCTURING_BAND_PERCENT', 90),
        'min_count' => (int) env('AML_STRUCTURING_MIN_COUNT', 3),
        'window_hours' => 24,
    ],

    'velocity' => [
        'multiplier' => (float) env('AML_VELOCITY_MULTIPLIER', 5),
        'min_amount' => (float) env('AML_VELOCITY_MIN_AMOUNT', 200000),
        'baseline_days' => 30,
    ],

    'pass_through' => [
        'min_credits' => (float) env('AML_PASS_THROUGH_MIN_CREDITS', 100000),
        'out_ratio' => (float) env('AML_PASS_THROUGH_OUT_RATIO', 0.8),
        'window_hours' => 24,
    ],

    'frequency' => [
        'max_per_hour' => (int) env('AML_FREQUENCY_MAX_PER_HOUR', 20),
    ],

    'risk' => [
        'medium_from' => (int) env('AML_RISK_MEDIUM_FROM', 30),
        'high_from' => (int) env('AML_RISK_HIGH_FROM', 60),
        'high_volume' => (float) env('AML_RISK_HIGH_VOLUME', 5000000),
        'very_high_volume' => (float) env('AML_RISK_VERY_HIGH_VOLUME', 20000000),
    ],

    // Who is emailed whsen new alerts are raised, in addition to every
    // active admin with the "compliance" role.
    'alert_email' => env('AML_ALERT_EMAIL', env('ADMIN_ALERT_EMAIL')),

];