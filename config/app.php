<?php

declare(strict_types=1);

return [
    'name' => (string) env('APP_NAME', 'Education ERP'),
    'environment' => (string) env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/'),
    'timezone' => (string) env('APP_TIMEZONE', 'Asia/Kolkata'),
    'locale' => (string) env('APP_LOCALE', 'en'),
    'fallback_locale' => (string) env('APP_FALLBACK_LOCALE', 'en'),
    'key' => (string) env('APP_KEY', ''),
];
