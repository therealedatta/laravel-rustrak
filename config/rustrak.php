<?php

use TheRealEdatta\Rustrak\Privacy\Redactor;

return [
    /*
    |--------------------------------------------------------------------------
    | Rustrak Receiver
    |--------------------------------------------------------------------------
    |
    | POST /monitoring is always registered. Forwarding is off by default.
    | Set SENTRY_BROWSER_DSN to true to share the PHP project or supply
    | a separate private DSN. The optional Vite plugin reads
    | the same environment variables at build time.
    |
    */
    'dsn' => env('SENTRY_LARAVEL_DSN', env('SENTRY_DSN')),
    'browser_dsn' => env('SENTRY_BROWSER_DSN', false),

    'requests_per_minute' => env('RUSTRAK_REQUESTS_PER_MINUTE', 60),

    // Allow initSentry() on pages rendered by Laravel tests.
    'report_during_tests' => false,

    // Turn off if inertia:start-ssr or an application listener already reports the same failures.
    'report_ssr_failures' => true,

    // Include the authenticated Laravel user's internal ID on PHP errors in HTTP routes.
    'user_id' => env('SENTRY_USER_ID', true),

    'privacy' => env('RUSTRAK_PRIVACY', true),

    // Replace this invokable class to customize filtering for both SDKs.
    'privacy_filter' => Redactor::class,
];
