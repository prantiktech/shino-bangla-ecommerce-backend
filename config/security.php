<?php

$isLocalOrTesting = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Comma separated proxy addresses or CIDR ranges, or "*" to trust whatever
    | sits in front of the app. Read here rather than in bootstrap/app.php so
    | that the value survives 'php artisan config:cache', which stops .env from
    | being loaded at all.
    |
    */

    'trusted_proxies' => match (true) {
        env('TRUSTED_PROXIES') === '*' => '*',
        (string) env('TRUSTED_PROXIES', '') !== '' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES'))
        ))),
        default => null,
    },

    /*
    |--------------------------------------------------------------------------
    | HTTP Strict Transport Security
    |--------------------------------------------------------------------------
    |
    | Only switch this on once https is terminated for the API host and every
    | subdomain it covers. The header is sent on secure requests only, so it is
    | inert locally even when enabled.
    |
    */

    'hsts' => [
        'enabled' => (bool) env('SECURITY_HSTS_ENABLED', false),
        'max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Policy
    |--------------------------------------------------------------------------
    |
    | `min_length` and the breach check are the staff policy: applied when a
    | staff account is created, or its password changed or reset. The breach
    | check calls the haveibeenpwned k-anonymity API, so it is disabled in
    | local and testing environments to keep suites offline.
    |
    | Customers only need `customer_min_length` characters, of any kind
    | (owner's decision, 2026-10-12).
    |
    */

    'password' => [
        'min_length' => (int) env('AUTH_PASSWORD_MIN_LENGTH', 12),
        'customer_min_length' => (int) env('AUTH_CUSTOMER_PASSWORD_MIN_LENGTH', 4),
        'uncompromised' => (bool) env('AUTH_PASSWORD_UNCOMPROMISED', ! $isLocalOrTesting),
    ],

    /*
    |--------------------------------------------------------------------------
    | First Administrator
    |--------------------------------------------------------------------------
    |
    | Used once, by the database seeder, to create the initial super
    | administrator. Leave ADMIN_PASSWORD empty in production and set it only
    | for the single seeding run that bootstraps the store.
    |
    */

    'admin' => [
        'name' => (string) env('ADMIN_NAME', 'Store Owner'),
        'email' => (string) env('ADMIN_EMAIL', ''),
        'password' => (string) env('ADMIN_PASSWORD', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | API Documentation Access
    |--------------------------------------------------------------------------
    |
    | The OpenAPI UI at /docs/api is open in local development and closed
    | everywhere else. Setting a token re-opens it outside local to whoever
    | presents that token, which is how a staging environment hands the spec to
    | the frontend developers without publishing it.
    |
    */

    'docs_token' => (string) env('SCRAMBLE_DOCS_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Rate Limits
    |--------------------------------------------------------------------------
    |
    | Requests allowed per minute. The authentication limits are deliberately
    | far tighter than the general API limit: they are the endpoints that are
    | worth brute forcing. See App\Providers\AppServiceProvider.
    |
    */

    'rate_limits' => [
        'api' => (int) env('RATE_LIMIT_API', 60),
        'guest' => (int) env('RATE_LIMIT_GUEST', 120),
        'login' => (int) env('RATE_LIMIT_LOGIN', 5),
        'register' => (int) env('RATE_LIMIT_REGISTER', 10),
        'password_reset' => (int) env('RATE_LIMIT_PASSWORD_RESET', 5),
        'otp_send' => (int) env('RATE_LIMIT_OTP_SEND', 5),
        'otp_verify' => (int) env('RATE_LIMIT_OTP_VERIFY', 10),
        'google' => (int) env('RATE_LIMIT_GOOGLE', 10),
        'catalog' => (int) env('RATE_LIMIT_CATALOG', 300),
        'courier_webhook' => (int) env('RATE_LIMIT_COURIER_WEBHOOK', 600),
        'guest_order' => (int) env('RATE_LIMIT_GUEST_ORDER', 5),
        'order_track' => (int) env('RATE_LIMIT_ORDER_TRACK', 20),
        'payment_start' => (int) env('RATE_LIMIT_PAYMENT_START', 10),
        'contact' => (int) env('RATE_LIMIT_CONTACT', 5),
        'business_application' => (int) env('RATE_LIMIT_BUSINESS_APPLICATION', 5),
        'review_photo' => (int) env('RATE_LIMIT_REVIEW_PHOTO', 20),
        'review' => (int) env('RATE_LIMIT_REVIEW', 10),
        'track' => (int) env('RATE_LIMIT_TRACK', 120),
        'incomplete_order' => (int) env('RATE_LIMIT_INCOMPLETE_ORDER', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | One-time codes
    |--------------------------------------------------------------------------
    |
    | Six digit codes sent by email or SMS to verify an account, reset a
    | password or confirm a new contact address. A code dies after
    | `max_attempts` wrong guesses. Sending is limited per address or number -
    | whether or not an account exists there - to one per `resend_seconds` and
    | `max_per_hour` in total, because every text message costs money.
    |
    */

    'otp' => [
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 5),
        'max_attempts' => (int) env('OTP_MAX_ATTEMPTS', 5),
        'resend_seconds' => (int) env('OTP_RESEND_SECONDS', 60),
        'max_per_hour' => (int) env('OTP_MAX_PER_HOUR', 5),

        /*
        | A fixed code that always verifies a mobile number, so sign-up by
        | phone can be tested before an SMS gateway exists. There is no
        | gateway yet, so a real code cannot reach anybody's handset.
        |
        | It is a master key to every phone number in the database, so it is
        | fenced in three ways:
        |
        |   - it works only for phone numbers, never email, which has a
        |     working delivery route already;
        |   - it is ignored outright when APP_ENV is production, whatever
        |     this is set to, so a copied .env cannot open the door;
        |   - every use is written to the security log.
        |
        | Set it empty - the default - to switch it off. Delete it from the
        | environment the day the gateway is connected.
        */
        'master_code' => (string) env('OTP_MASTER_CODE', ''),
    ],

    /*
    | Accounts that never verify their email or phone are deleted after this
    | many hours, so an abandoned sign-up does not hold the address hostage.
    */

    'unverified_account_ttl_hours' => (int) env('UNVERIFIED_ACCOUNT_TTL_HOURS', 48),

    /*
    | A visitor's cart that nobody has added to or changed for this many days
    | is marked abandoned every night, and its token stops opening it.
    | Customers' carts are kept: they belong to the account.
    */

    'visitor_cart_ttl_days' => (int) env('VISITOR_CART_TTL_DAYS', 30),

];
