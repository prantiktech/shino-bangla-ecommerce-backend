<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SMS driver
    |--------------------------------------------------------------------------
    |
    | How text messages (one-time codes, order updates) are delivered. Only
    | `log` exists today: messages are written to the application log instead
    | of being sent. Connecting a gateway is a new driver in
    | App\Services\Sms\SmsManager, selected here.
    |
    */

    'driver' => env('SMS_DRIVER', 'log'),

    'drivers' => [

        'log' => [
            // A logging channel from config/logging.php; null means the default.
            'channel' => env('SMS_LOG_CHANNEL'),
        ],

    ],

];
