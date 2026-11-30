<?php

/*
| Bills: airtime, data, electricity and cable TV. Built the DuraPay way:
|
|   airtime      DataStation
|   data         MostCheapest, plans from resources/data/data_plans.json
|   electricity  MostCheapest
|   cable TV     MostCheapest
|
| The price always comes from SecureVest, never from the app:
|   data   the plan's cost in the plans file + the markup below
|          (or "selling_price" set on a plan in the file)
|   cable  the plan's price in bill_plans
*/

return [

    // Left empty, the existing services.datastation settings are used.
    'datastation' => [
        'base_url' => env('BILLS_DATASTATION_BASE_URL'),
        'token' => env('BILLS_DATASTATION_TOKEN'),
    ],

    'mostcheapest' => [
        'base_url' => rtrim((string) env('MOSTCHEAPEST_BASE_URL', 'https://mostcheapestdata.com'), '/'),
        'key' => env('MOSTCHEAPEST_KEY'),
    ],

    'data' => [
        // The provider's "Dataplans" section (the full /api/user/ response also works).
        // Kept out of public/ on purpose.
        'plans_file' => env('BILLS_DATA_PLANS_FILE', resource_path('data/data_plans.json')),

        // Naira added to the provider's cost.
        'markup' => (float) env('BILLS_DATA_MARKUP', 20),

        // The provider uses this price to mean "switched off".
        'unavailable_price' => (float) env('BILLS_DATA_UNAVAILABLE_PRICE', 10000),
    ],

    'limits' => [
        'airtime_min' => 50,
        'airtime_max' => 50_000,
        'electricity_min' => 500,
        'electricity_max' => 500_000,
    ],
];
