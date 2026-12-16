<?php

declare(strict_types=1);

return [
    'name' => env('APP_NAME', 'VVU Document Tracking System'),
    'env' => env('APP_ENV', 'production'),
    // Never on in production, even if APP_DEBUG=true is left in .env (it would expose stack traces).
    'debug' => (bool) env('APP_DEBUG', false) && env('APP_ENV', 'production') !== 'production',
    'url' => rtrim((string) env('APP_URL', 'http://localhost:8000'), '/'),
    'timezone' => env('APP_TIMEZONE', 'Africa/Accra'),
    // Secret used to encrypt stored secrets (the SMTP password saved in Admin > Settings).
    'key' => (string) env('APP_KEY', ''),

    'session' => [
        'name' => 'vvu_dts_session',
        // Idle timeout in minutes (FR-1).
        'lifetime_minutes' => (int) env('SESSION_LIFETIME_MINUTES', 30),
        // Secure cookies are forced in production; also enabled whenever APP_URL is https.
        'secure' => env('APP_ENV', 'production') === 'production'
            || str_starts_with((string) env('APP_URL', ''), 'https://'),
        'same_site' => 'Lax',
    ],

    'log_path' => 'storage/logs/app.log',
];
