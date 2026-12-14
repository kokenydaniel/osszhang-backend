<?php

/*
|--------------------------------------------------------------------------
| Passkeys (WebAuthn / Face ID)
|--------------------------------------------------------------------------
|
| The frontend PWA lives on a different origin than this API, so the
| relying party ID and the allowed origins must describe the FRONTEND,
| not the API host:
|
|   WEBAUTHN_RP_ID=osszhang.vercel.app
|   WEBAUTHN_ORIGINS=https://osszhang.vercel.app
|
| Passkeys are bound to the RP ID by the authenticator (rpIdHash in
| authenticatorData) and the browser only runs a ceremony when the page
| origin is a registrable suffix match for the RP ID, so these values
| must never point at the fly.dev API host.
|
| For local development set WEBAUTHN_RP_ID=localhost and
| WEBAUTHN_ORIGINS=http://localhost:3000 in .env (a passkey created for
| localhost is a different credential from the production one).
|
| PASSKEYS_ENABLED=false is the emergency kill switch: every passkey
| endpoint answers 404 and password login is completely unaffected.
|
*/

$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env(
        'WEBAUTHN_ORIGINS',
        env('WEBAUTHN_ORIGIN', 'https://osszhang.vercel.app')
    ))
)));

if (env('APP_ENV', 'production') !== 'production') {
    // Local dev origins. Harmless in production terms (the authenticator
    // still binds assertions to the RP ID above), but only added outside
    // production to keep the production allow-list exact.
    $origins = array_values(array_unique([
        ...$origins,
        'http://localhost:3000',
        'http://127.0.0.1:3000',
    ]));
}

return [

    'enabled' => filter_var(env('PASSKEYS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // Relying Party ID: the frontend domain (see above).
    'relying_party_id' => env('WEBAUTHN_RP_ID', 'osszhang.vercel.app'),

    // Origins allowed to complete WebAuthn ceremonies.
    'allowed_origins' => $origins,

    // Secret for deriving stable opaque user handles. Defaults to APP_KEY;
    // set explicitly before rotating APP_KEY or existing passkeys break.
    'user_handle_secret' => env('PASSKEYS_USER_HANDLE_SECRET', env('APP_KEY')),

    // WebAuthn ceremony timeout in milliseconds (browser prompt).
    'timeout' => 60000,

    // Server-side challenge lifetime in seconds. Challenges are stored in
    // the cache (stateless across API calls / machines), single-use, and
    // bound to the ceremony type (and to the user for registration).
    'challenge_ttl' => 300,

    // The package's own session-based routes/controllers are NOT used
    // (Passkeys::ignoreRoutes() in AppServiceProvider); these keys only
    // exist so the package config shape stays complete. Our token-API
    // endpoints live in routes/api.php (PasskeyController).
    'guard' => 'sanctum',
    'middleware' => [],
    'management_middleware' => [],
    'throttle' => null,
    'redirect' => '/',

];
