<?php

return [

    // Shown in the app's Customer Service Center. Leave a value empty to hide it.
    'email' => env('SUPPORT_EMAIL', 'support@securevests.com'),
    'phone' => env('SUPPORT_PHONE', ''),
    'whatsapp' => env('SUPPORT_WHATSAPP', ''),
    'hours' => env('SUPPORT_HOURS', 'Monday to Friday, 9am to 5pm'),

    // A customer can have this many complaints open at once.
    'max_open_tickets' => 5,

    'categories' => [
        'transaction' => 'A transfer or payment',
        'funding' => 'Funding my wallet',
        'savings' => 'Savings',
        'bills' => 'Airtime, data or bills',
        'cards' => 'Cards',
        'verification' => 'Verification and limits',
        'account' => 'My account or sign-in',
        'other' => 'Something else',
    ],

];
