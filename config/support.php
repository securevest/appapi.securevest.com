<?php

/*
 * Customer Service Center.
 *
 * The contact details customers see (email, phone, WhatsApp, hours) are set
 * by admins in the dashboard (Settings > Support contacts) and kept in
 * support_settings. The values below are only the starting defaults.
 */
return [
    'defaults' => [
        'email' => 'support@securevests.com',
        'phone' => '08168208565',
        'whatsapp' => '08038232080',
        'hours' => '24hrs',
    ],

    // Complaints a customer can have open at once.
    'max_open_tickets' => 5,

    'categories' => [
        'transaction' => 'A transfer or payment',
        'funding' => 'Adding money',
        'savings' => 'Savings',
        'bills' => 'Airtime, data and bills',
        'cards' => 'Dollar cards',
        'verification' => 'Verification and limits',
        'account' => 'My account',
        'other' => 'Something else',
    ],
];
