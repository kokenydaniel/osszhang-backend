<?php

namespace App\Services\PushNotifications;

use App\Models\User;
use App\Notifications\GenericPushNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;

/**
 * Sends through the laravel-notification-channels/webpush channel
 * (VAPID + payload encryption are handled by the package/Minishlink —
 * no hand-rolled crypto). The package dispatches NotificationSent /
 * NotificationFailed per subscription and prunes expired endpoints;
 * those events give us real sent/failed counts for the test endpoint
 * and the delivery log.
 */
class WebPushSender implements PushSender
{
    public function send(User $user, PushPayload $payload): PushSendResult
    {
        $subscriptionsBefore = $user->pushSubscriptions()->count();
        if ($subscriptionsBefore === 0) {
            return new PushSendResult;
        }

        $sent = 0;
        $failed = 0;

        $onSent = function (NotificationSent $event) use ($user, &$sent) {
            if ($this->belongsTo($event->subscription, $user)) {
                $sent++;
            }
        };
        $onFailed = function (NotificationFailed $event) use ($user, &$failed) {
            if ($this->belongsTo($event->subscription, $user)) {
                $failed++;
            }
        };

        Event::listen(NotificationSent::class, $onSent);
        Event::listen(NotificationFailed::class, $onFailed);

        try {
            $user->notify(new GenericPushNotification($payload));
        } catch (\Throwable $e) {
            Log::warning('push.send_failed', [
                'user_id' => $user->id,
                'exception' => $e::class,
            ]);
            // Whatever was not reported as sent counts as failed.
            $failed = max($failed, $subscriptionsBefore - $sent);
        } finally {
            // No other listeners are registered for these package events
            // in this app, so forgetting them only removes ours.
            Event::forget(NotificationSent::class);
            Event::forget(NotificationFailed::class);
        }

        $pruned = max(0, $subscriptionsBefore - $user->pushSubscriptions()->count());

        return new PushSendResult(sent: $sent, failed: $failed, pruned: $pruned);
    }

    private function belongsTo(object $subscription, User $user): bool
    {
        return ($subscription->subscribable_type ?? null) === $user->getMorphClass()
            && (int) ($subscription->subscribable_id ?? 0) === (int) $user->getKey();
    }
}
