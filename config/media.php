<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Media driver
    |--------------------------------------------------------------------------
    |
    | Where catalogue and storefront images are stored. Only `local` exists
    | today: it writes to a filesystem disk and makes resized WebP copies. An
    | external media service is added as another driver in
    | App\Services\Media\MediaManager and selected here, without any change to
    | the endpoints or the database, which only ever hold the returned links.
    |
    | System files - the store logo, favicon, invoices, exports - never go
    | through this driver; they stay on the API's own storage.
    |
    */

    'driver' => env('MEDIA_DRIVER', 'local'),

    /*
    | Upload limits. The pixel limit guards against decompression bombs: a
    | small file that decodes to an enormous bitmap and exhausts memory.
    */

    'max_upload_kb' => (int) env('MEDIA_MAX_UPLOAD_KB', 5120),

    'max_dimension' => (int) env('MEDIA_MAX_DIMENSION', 8000),

    /*
    | Uploads not attached to anything within this many hours are deleted.
    */

    'unattached_ttl_hours' => (int) env('MEDIA_UNATTACHED_TTL_HOURS', 24),

    'drivers' => [

        'local' => [
            'disk' => env('MEDIA_DISK', 'public'),
            'directory' => 'media',
            'quality' => (int) env('MEDIA_WEBP_QUALITY', 80),

            // Longest edge, in pixels, of each rendition. Images are only ever
            // scaled down, never up. `full` is also the canonical `url`.
            'sizes' => [
                'thumb' => 200,
                'card' => 600,
                'full' => 1600,
            ],
        ],

    ],

];
