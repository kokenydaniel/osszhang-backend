<?php

namespace App\Notifications;

use App\Services\PushNotifications\PushPayload;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

class GenericPushNotification extends Notification
{
    public function __construct(
        private readonly PushPayload $payload,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->payload->title)
            ->body($this->payload->body)
            ->tag($this->payload->tag)
            ->data(array_merge($this->payload->data, ['url' => $this->payload->url]))
            // A summary is stale by tomorrow; do not deliver it late.
            ->options(['TTL' => 43200, 'urgency' => 'normal']);
    }
}
