<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\UserPushPreference;
use App\Services\PushNotifications\PushSendResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class PushNotificationApiTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPush();
    }

    public function test_config_requires_authentication(): void
    {
        $this->getJson('/api/push-notifications/config')->assertUnauthorized();
        $this->putJson('/api/push-notifications/preferences', [
            'enabled' => true, 'utilities' => true, 'meters' => true,
            'debts' => true, 'insurance' => true,
        ])->assertUnauthorized();
        $this->postJson('/api/push-notifications/test')->assertUnauthorized();
    }

    public function test_config_defaults_to_off_and_never_exposes_private_key(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/push-notifications/config')
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.vapid_public_key', 'test-public-key')
            ->assertJsonPath('data.preferences.enabled', false)
            ->assertJsonPath('data.preferences.budget', true)
            ->assertJsonPath('data.preferences.utilities', true)
            ->assertJsonPath('data.preferences.meters', true)
            ->assertJsonPath('data.preferences.debts', true)
            ->assertJsonPath('data.preferences.insurance', true)
            ->assertJsonPath('data.subscription_count', 0);

        $this->assertStringNotContainsString('test-private-key-must-not-leak', $response->getContent());
        $this->assertDatabaseCount('user_push_preferences', 0);
    }

    public function test_config_reports_not_configured_without_full_vapid_triple(): void
    {
        config(['webpush.vapid.private_key' => null]);
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $this->getJson('/api/push-notifications/config')
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.vapid_public_key', null);
    }

    public function test_preferences_can_be_updated_and_validated(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        // Old frontend shape: no budget key. Omitted budget keeps its
        // default instead of failing validation.
        $this->putJson('/api/push-notifications/preferences', [
            'enabled' => true,
            'utilities' => true,
            'meters' => false,
            'debts' => true,
            'insurance' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.preferences.enabled', true)
            ->assertJsonPath('data.preferences.budget', true)
            ->assertJsonPath('data.preferences.meters', false)
            ->assertJsonPath('data.preferences.insurance', false);

        // New frontend shape: debts/insurance may be omitted and keep
        // their stored values.
        $this->putJson('/api/push-notifications/preferences', [
            'enabled' => true,
            'budget' => false,
            'utilities' => false,
            'meters' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.preferences.budget', false)
            ->assertJsonPath('data.preferences.utilities', false)
            ->assertJsonPath('data.preferences.meters', true)
            ->assertJsonPath('data.preferences.debts', true)
            ->assertJsonPath('data.preferences.insurance', false);

        $this->getJson('/api/push-notifications/config')
            ->assertJsonPath('data.preferences.enabled', true)
            ->assertJsonPath('data.preferences.budget', false)
            ->assertJsonPath('data.preferences.meters', true);

        $this->putJson('/api/push-notifications/preferences', [])
            ->assertUnprocessable();
        $this->putJson('/api/push-notifications/preferences', [
            'enabled' => true, 'budget' => 'not-a-boolean',
        ])->assertUnprocessable();
    }

    public function test_subscription_upsert_enables_push_and_counts_devices(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $payload = [
            'endpoint' => 'https://push.example.com/device-1',
            'keys' => ['p256dh' => 'key-1', 'auth' => 'auth-1'],
            'content_encoding' => 'aes128gcm',
            'user_agent' => 'TestBrowser/1.0',
        ];

        $this->postJson('/api/push-notifications/subscriptions', $payload)
            ->assertOk()
            ->assertJsonPath('data.preferences.enabled', true)
            ->assertJsonPath('data.preferences.utilities', true)
            ->assertJsonPath('data.subscription_count', 1);

        // Same endpoint again: upsert, no duplicate, keys refreshed.
        $payload['keys'] = ['p256dh' => 'key-2', 'auth' => 'auth-2'];
        $this->postJson('/api/push-notifications/subscriptions', $payload)
            ->assertOk()
            ->assertJsonPath('data.subscription_count', 1);
        $this->assertSame('key-2', PushSubscription::first()->public_key);

        $payload['endpoint'] = 'https://push.example.com/device-2';
        $this->postJson('/api/push-notifications/subscriptions', $payload)
            ->assertOk()
            ->assertJsonPath('data.subscription_count', 2);
    }

    public function test_subscription_preserves_existing_category_preferences(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        UserPushPreference::create([
            'user_id' => $user->id, 'enabled' => false,
            'budget' => false, 'utilities' => false, 'meters' => true, 'debts' => false, 'insurance' => true,
        ]);
        Sanctum::actingAs($user);

        $this->postJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/device-1',
            'keys' => ['p256dh' => 'key', 'auth' => 'auth'],
        ])
            ->assertOk()
            ->assertJsonPath('data.preferences.enabled', true)
            ->assertJsonPath('data.preferences.budget', false)
            ->assertJsonPath('data.preferences.utilities', false)
            ->assertJsonPath('data.preferences.debts', false);
    }

    public function test_subscription_validation(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $this->postJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'http://push.example.com/insecure',
            'keys' => ['p256dh' => 'key', 'auth' => 'auth'],
        ])->assertUnprocessable();

        $this->postJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/device-1',
        ])->assertUnprocessable();
    }

    public function test_unsubscribe_own_device_disables_when_last_one_removed(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $this->enablePush($user);
        $this->addSubscription($user, 'https://push.example.com/device-1');
        $this->addSubscription($user, 'https://push.example.com/device-2');
        Sanctum::actingAs($user);

        $this->deleteJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/device-1',
        ])
            ->assertOk()
            ->assertJsonPath('data.subscription_count', 1)
            ->assertJsonPath('data.preferences.enabled', true);

        $this->deleteJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/device-2',
        ])
            ->assertOk()
            ->assertJsonPath('data.subscription_count', 0)
            ->assertJsonPath('data.preferences.enabled', false);
    }

    public function test_unsubscribe_cannot_delete_another_users_subscription(): void
    {
        $household = $this->makeHousehold();
        $owner = $this->makeUser($household);
        $other = $this->makeUser($household);
        $this->enablePush($owner);
        $this->addSubscription($owner, 'https://push.example.com/owner-device');

        Sanctum::actingAs($other);
        $this->deleteJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/owner-device',
        ])
            ->assertOk()
            ->assertJsonPath('data.subscription_count', 0);

        $this->assertDatabaseHas('push_subscriptions', [
            'endpoint' => 'https://push.example.com/owner-device',
            'subscribable_id' => $owner->id,
        ]);
    }

    public function test_subscribing_same_endpoint_moves_it_and_disables_previous_owner(): void
    {
        $household = $this->makeHousehold();
        $previous = $this->makeUser($household);
        $current = $this->makeUser($household);
        $this->enablePush($previous);
        $this->addSubscription($previous, 'https://push.example.com/shared-device');

        Sanctum::actingAs($current);
        $this->postJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/shared-device',
            'keys' => ['p256dh' => 'key', 'auth' => 'auth'],
        ])->assertOk()->assertJsonPath('data.subscription_count', 1);

        $this->assertSame(0, $previous->pushSubscriptions()->count());
        $this->assertFalse((bool) $previous->pushPreference->fresh()->enabled);
    }

    public function test_reader_role_can_manage_own_push_settings(): void
    {
        $user = $this->makeUser($this->makeHousehold(), ['role' => 'reader']);
        $this->fakePushSender();
        Sanctum::actingAs($user);

        $this->putJson('/api/push-notifications/preferences', [
            'enabled' => true, 'utilities' => true, 'meters' => true,
            'debts' => true, 'insurance' => true,
        ])->assertOk();

        $this->postJson('/api/push-notifications/subscriptions', [
            'endpoint' => 'https://push.example.com/reader-device',
            'keys' => ['p256dh' => 'key', 'auth' => 'auth'],
        ])->assertOk();

        $this->postJson('/api/push-notifications/test')
            ->assertOk()
            ->assertJsonPath('data.sent', 1);
    }

    public function test_test_notification_errors_are_clear(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $this->fakePushSender();
        Sanctum::actingAs($user);

        // Disabled (default off).
        $this->postJson('/api/push-notifications/test')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'push_disabled');

        // Enabled but no device.
        $this->enablePush($user);
        $this->postJson('/api/push-notifications/test')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'push_no_subscription');

        // Device present but server not configured.
        $this->addSubscription($user);
        config(['webpush.vapid.subject' => null]);
        $this->postJson('/api/push-notifications/test')
            ->assertStatus(503)
            ->assertJsonPath('code', 'push_not_configured');
    }

    public function test_test_notification_sends_only_to_current_user(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $other = $this->makeUser($household);
        $this->enablePush($user);
        $this->enablePush($other);
        $this->addSubscription($user);
        $this->addSubscription($user);
        $this->addSubscription($other);
        $fake = $this->fakePushSender(new PushSendResult(sent: 2, failed: 0));

        Sanctum::actingAs($user);
        $this->postJson('/api/push-notifications/test')
            ->assertOk()
            ->assertJsonPath('data.sent', 2)
            ->assertJsonPath('data.failed', 0)
            ->assertJsonPath('data.subscription_count', 2);

        $this->assertCount(1, $fake->sent);
        $this->assertSame($user->id, $fake->sent[0]['user_id']);
        $this->assertSame('/settings', $fake->sent[0]['payload']->url);
    }

    public function test_test_notification_reports_total_send_failure(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $this->enablePush($user);
        $this->addSubscription($user);
        $this->fakePushSender(new PushSendResult(sent: 0, failed: 1));

        Sanctum::actingAs($user);
        $this->postJson('/api/push-notifications/test')
            ->assertStatus(502)
            ->assertJsonPath('code', 'push_send_failed');
    }
}
