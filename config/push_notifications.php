<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Daily summary
    |--------------------------------------------------------------------------
    |
    | Push notifications are opt-in per user (default off). The hourly
    | maintenance cron sends at most one summary per user per local day,
    | on the first run at or after this local time.
    |
    */

    'timezone' => env('PUSH_NOTIFICATIONS_TIMEZONE', 'Europe/Budapest'),

    'daily_summary_hour' => 8,

    // A utility bill counts when it is unpaid and due within this many
    // days (overdue bills always count).
    'utilities_due_within_days' => 3,

    // Click targets (frontend routes). The summary uses the single
    // affected module, or the dashboard when several categories apply.
    'urls' => [
        'dashboard' => '/',
        'utilities' => '/utilities',
        'meters' => '/meters',
        'debts' => '/debts',
        'insurance' => '/insurance',
        'settings' => '/settings',
    ],

];
