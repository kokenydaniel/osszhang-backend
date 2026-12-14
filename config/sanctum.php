<?php

use Laravel\Sanctum\Sanctum;

return [

    'stateful' => array_values(array_unique(array_filter(array_merge(
        explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
            '%s%s',
            'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
            Sanctum::currentApplicationUrlWithPort(),
        ))),
        array_filter([
            parse_url((string) env('FRONTEND_URL', ''), PHP_URL_HOST) ?: null,
            'osszhang.vercel.app',
        ]),
    )))),

    'guard' => ['web'],

    // Minutes until an API token expires (default: 30 days). Existing
    // tokens older than this stop working and the user must log in again.
    'expiration' => (int) env('SANCTUM_TOKEN_EXPIRATION_MINUTES', 60 * 24 * 30),

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    // Live tokens kept per user at login; older sessions are pruned.
    'max_tokens_per_user' => (int) env('SANCTUM_MAX_TOKENS_PER_USER', 10),

    'middleware' => [
        'authenticate_session' => Laravel\Sanctum\Http\Middleware\AuthenticateSession::class,
        'encrypt_cookies' => Illuminate\Cookie\Middleware\EncryptCookies::class,
        'validate_csrf_token' => Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    ],

];
