<?php

use App\Models\PushSubscription;

return [

    /*
    |--------------------------------------------------------------------------
    | VAPID
    |--------------------------------------------------------------------------
    |
    | Keys are provided only through environment variables / Fly secrets.
    | Never commit real values. Rotating the key pair invalidates every
    | existing browser subscription, so generate it once and keep it.
    | VAPID_SUBJECT must be a mailto: address or an https: URL with a real
    | TLD; Apple (Safari/iOS) rejects pushes without a valid subject.
    |
    */

    'vapid' => [
        'subject' => env('VAPID_SUBJECT'),
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'pem_file' => env('VAPID_PEM_FILE'),
    ],

    'model' => PushSubscription::class,

    'table_name' => env('WEBPUSH_DB_TABLE', 'push_subscriptions'),

    'database_connection' => env('WEBPUSH_DB_CONNECTION'),

    'automatic_padding' => env('WEBPUSH_AUTOMATIC_PADDING', true),

    'client_options' => [
        'timeout' => 10,
    ],

];
