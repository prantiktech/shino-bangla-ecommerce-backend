<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Couriers
    |--------------------------------------------------------------------------
    |
    | The keys for each courier are not here: the owner enters them in the back
    | office (Couriers), and they are stored encrypted in `courier_accounts`.
    | These are only the limits on how this application talks to them.
    |
    */

    // Seconds to wait for a courier to answer before giving up.
    'timeout' => (int) env('COURIER_TIMEOUT', 20),

    // How long a courier's city, zone, area and pickup store lists are kept
    // before being fetched again. They change a few times a year.
    'lookup_cache_hours' => (int) env('COURIER_LOOKUP_CACHE_HOURS', 24),

    // Parcels still on the road are checked on a schedule in case a courier's
    // webhook never arrives. After this many days a parcel is left alone.
    'track_for_days' => (int) env('COURIER_TRACK_FOR_DAYS', 45),

];
