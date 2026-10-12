<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Fraud-check provider
    |--------------------------------------------------------------------------
    |
    | The service staff can ask, from an order's Fraud check tab, how a mobile
    | number's parcels have gone across every courier. The owner enters its
    | API key and switches it on in the back office (Fraud check settings);
    | the key is stored encrypted in `fraud_check_accounts`, not here.
    |
    | `FRAUD_CHECK_DRIVER` is only for a provider registered in code with
    | FraudCheckManager::extend(); leave it empty in production.
    |
    | Checkout never asks the provider. Blocking at checkout uses only this
    | shop's own orders (owner's decision), so a slow or paid lookup never
    | stands between a customer and the order button.
    |
    */

    'driver' => env('FRAUD_CHECK_DRIVER'),

    // Seconds to wait for the provider before telling staff it is unavailable.
    'timeout' => (int) env('FRAUD_CHECK_TIMEOUT', 10),

    // The address offered on the settings screen; the owner's own entry is
    // what is used.
    'drivers' => [
        'fraudchecker' => [
            'url' => env('FRAUD_CHECKER_URL', 'https://fraudchecker.link/api/v1/qc/'),
        ],
    ],

];
