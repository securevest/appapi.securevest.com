<?php

return [
    /*
     * When true, customers can't move money until compliance clears them.
     * Never set this to false in production. Locally you may set
     * SCREENING_ENFORCE=false to test money flows without screening.
     */
    'enforce' => env('SCREENING_ENFORCE', true),

    /*
     * Lists the MLCO must confirm were checked for every customer.
     * Every list here must be ticked before a decision is accepted.
     */
    'lists' => [
        'nigeria' => 'Nigeria Sanctions List (NIGSAC)',
        'un' => 'UN Security Council Consolidated List',
        'ofac' => 'US OFAC Specially Designated Nationals (SDN) List',
        'uk' => 'UK Sanctions List (OFSI)',
        'eu' => 'EU Consolidated Financial Sanctions List',
    ],

    // Emailed straight away when a possible or confirmed match is recorded.
    'alert_email' => env('SCREENING_ALERT_EMAIL', env('AML_ALERT_EMAIL')),
];