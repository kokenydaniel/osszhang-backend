<?php

namespace Tests\Feature;

use App\Services\PushNotifications\PushPayload;
use App\Services\PushNotifications\WebPushSender;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Minishlink\WebPush\MessageSentReport;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class WebPushSenderTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPush();
    }

    public function test_counts_sent_failed_and_pruned_from_package_events(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $ok = $this->addSubscription($user, 'https://push.example.com/ok');
        $expired = $this->addSubscription($user, 'https://push.example.com/expired');

        // Fake channel: first subscription succeeds, second fails and is
        // pruned (mirroring the package ReportHandler behaviour).
        $channel = new class($ok, $expired) extends WebPushChannel
        {
            public function __construct(private $ok, private $expired) {}

            public function send(mixed $notifiable, Notification $notification): array
            {
                $message = new WebPushMessage;
                Event::dispatch(new NotificationSent(
                    new MessageSentReport(new Request('POST', $this->ok->endpoint)),
                    $this->ok,
                    $message,
                ));
                $this->expired->delete();
                Event::dispatch(new NotificationFailed(
                    new MessageSentReport(new Request('POST', $this->expired->endpoint), null, false, 'Gone'),
                    $this->expired,
                    $message,
                ));

                return [];
            }
        };
        $this->app->instance(WebPushChannel::class, $channel);

        $result = app(WebPushSender::class)->send($user, new PushPayload(
            title: 'Teszt',
            body: 'Teszt',
            url: '/',
            tag: 'test',
        ));

        $this->assertSame(1, $result->sent);
        $this->assertSame(1, $result->failed);
        $this->assertSame(1, $result->pruned);
        $this->assertSame(1, $user->pushSubscriptions()->count());
    }

    public function test_no_subscriptions_sends_nothing(): void
    {
        $user = $this->makeUser($this->makeHousehold());

        $result = app(WebPushSender::class)->send($user, new PushPayload(
            title: 'Teszt',
            body: 'Teszt',
            url: '/',
            tag: 'test',
        ));

        $this->assertSame(0, $result->attempted());
    }
}
