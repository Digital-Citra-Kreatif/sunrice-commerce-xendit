<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Xendit keys
    |--------------------------------------------------------------------------
    |
    | A secret key (Settings → Developers → API Keys, with Money-in write
    | permission) and the webhook verification token (Settings → Developers
    | → Webhooks), for live mode and for test mode. Secrets stay in .env,
    | never in the store settings. The method's "Sandbox" switch in
    | Settings → Store → Payments picks the test keys. Without both keys of
    | the current mode the method is hidden at checkout.
    |
    */

    'secret_key' => env('XENDIT_SECRET_KEY'),
    'callback_token' => env('XENDIT_CALLBACK_TOKEN'),
    'sandbox_secret_key' => env('XENDIT_SANDBOX_SECRET_KEY'),
    'sandbox_callback_token' => env('XENDIT_SANDBOX_CALLBACK_TOKEN'),

    // Calls to Xendit: seconds to connect and to answer, and quick retries when it doesn't answer or fails (5xx).
    'http' => [
        'base_url' => env('XENDIT_BASE_URL', 'https://api.xendit.co'),
        'connect_timeout' => (int) env('XENDIT_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('XENDIT_TIMEOUT', 15),
        'retries' => (int) env('XENDIT_RETRIES', 2),
        'retry_delay_ms' => 300,
    ],

    // Failover: after `threshold` failed invoices within `window` seconds, checkout stops offering
    // Xendit for `cooldown` seconds and shoppers get the next method. 0 switches it off.
    'failover' => [
        'threshold' => (int) env('XENDIT_FAILOVER_THRESHOLD', 3),
        'window' => 300,
        'cooldown' => (int) env('XENDIT_FAILOVER_COOLDOWN', 300),
    ],

];
