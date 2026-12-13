<?php

namespace App\Services\PushNotifications;

use App\Models\User;

interface PushSender
{
    /**
     * Send a payload to every push subscription of the given user.
     * Implementations must not throw for individual endpoint failures;
     * expired subscriptions are pruned and counted as failed+pruned.
     */
    public function send(User $user, PushPayload $payload): PushSendResult;
}
