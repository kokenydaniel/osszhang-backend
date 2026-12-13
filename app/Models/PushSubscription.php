<?php

namespace App\Models;

use NotificationChannels\WebPush\PushSubscription as BasePushSubscription;

/**
 * Package-compatible subscription model with an extra user_agent column
 * (kept only so a user could later tell their devices apart; it is never
 * exposed through the API).
 */
class PushSubscription extends BasePushSubscription
{
    protected $fillable = [
        'endpoint',
        'public_key',
        'auth_token',
        'content_encoding',
        'user_agent',
    ];

    protected $hidden = [
        'public_key',
        'auth_token',
    ];
}
