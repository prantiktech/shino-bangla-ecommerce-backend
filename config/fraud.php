<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Fraud-check provider
    |--------------------------------------------------------------------------
    |
    | The service staff can ask, from an order's Fraud check tab, how a mobile
    | number's parcels have gone across every courier. None is chosen yet
    | (2026-10-12): adding one is a class implementing
    | App\Services\Fraud\FraudCheckProvider, a `create{Name}Provider()` method
    | on App\Services\Fraud\FraudCheckManager, and its keys below.
    |
    | Checkout never asks the provider. Blocking at checkout uses only this
    | shop's own orders (owner's decision), so a slow or paid lookup never
    | stands between a customer and the order button.
    |
    */

    'driver' => env('FRAUD_CHECK_DRIVER'),

    // Seconds to wait for the provider before telling staff it is unavailable.
    'timeout' => (int) env('FRAUD_CHECK_TIMEOUT', 10),

    'drivers' => [
        //
    ],

];
