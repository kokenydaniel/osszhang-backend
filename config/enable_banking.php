<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable Banking (Bank balance sync)
    |--------------------------------------------------------------------------
    |
    | Restricted-production / own-account use only: the household connects
    | its own bank account and the app reads the balance (no transactions).
    | The application id and the RSA private key come from the Enable
    | Banking control panel; on Fly they must be set as secrets, never
    | committed. The private key may be stored as a real PEM block or with
    | literal "\n" escapes (single-line secret) — both are accepted.
    |
    | The redirect URL must be registered verbatim in the Enable Banking
    | application settings; the bank sends the user back there with
    | ?code=...&state=... and the frontend forwards both to
    | POST /api/bank/callback.
    |
    */

    'enabled' => env('ENABLE_BANKING_ENABLED', true),

    'app_id' => env('ENABLE_BANKING_APP_ID'),

    'private_key' => env('ENABLE_BANKING_PRIVATE_KEY'),

    'base_url' => env('ENABLE_BANKING_BASE_URL', 'https://api.enablebanking.com'),

    'redirect_url' => env(
        'ENABLE_BANKING_REDIRECT_URL',
        'https://osszhang.vercel.app/bank/callback',
    ),

    // Frontend origin, used for status/setup hints and push click targets.
    'frontend_url' => env('FRONTEND_URL', 'https://osszhang.vercel.app'),

    // Consent lifetime requested from the bank. Enable Banking / PSD2 caps
    // this at 180 days; the service also honours a shorter per-bank
    // maximum_consent_validity when the ASPSP list reports one.
    'consent_days' => (int) env('ENABLE_BANKING_CONSENT_DAYS', 180),

    // Frontend route opened when the consent-expiry push is tapped.
    'settings_path' => env('ENABLE_BANKING_SETTINGS_PATH', '/settings'),

];
