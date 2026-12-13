<?php

namespace Tests\Feature\Concerns;

use App\Models\Household;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserPushPreference;
use App\Services\PushNotifications\PushPayload;
use App\Services\PushNotifications\PushSender;
use App\Services\PushNotifications\PushSendResult;
use App\Support\FeatureFlags;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

trait PushTestHelpers
{
    protected function setUpPush(): void
    {
        FeatureFlags::clearCache();
        config([
            'webpush.vapid.public_key' => 'test-public-key',
            'webpush.vapid.private_key' => 'test-private-key-must-not-leak',
            'webpush.vapid.subject' => 'mailto:test@example.com',
        ]);
    }

    protected function makeHousehold(array $overrides = []): Household
    {
        return Household::create(array_merge([
            'name' => 'Teszt háztartás',
            'invite_code' => 'TEST'.Str::upper(Str::random(6)),
            'categories' => ['Rezsi'],
            'budget_enabled' => true,
            'utilities_enabled' => true,
            'meters_enabled' => true,
            'debts_enabled' => true,
            'insurance_enabled' => true,
            'business_enabled' => true,
            'subscription_tier' => 'premium',
            'subscription_status' => 'active',
        ], $overrides));
    }

    protected function makeUser(Household $household, array $overrides = []): User
    {
        return User::create(array_merge([
            'first_name' => 'Teszt',
            'last_name' => 'Felhasználó',
            'username' => 'user_'.Str::lower(Str::random(10)),
            'password' => Hash::make('password'),
            'must_change_password' => false,
            'household_id' => $household->id,
            'role' => 'admin',
            'permissions' => ['budget', 'utilities', 'meters', 'debts', 'insurance'],
            'is_active' => true,
        ], $overrides));
    }

    protected function enablePush(User $user, array $categories = []): UserPushPreference
    {
        return UserPushPreference::create(array_merge([
            'user_id' => $user->id,
            'enabled' => true,
            'budget' => true,
            'utilities' => true,
            'meters' => true,
            'debts' => true,
            'insurance' => true,
        ], $categories));
    }

    protected function addSubscription(User $user, ?string $endpoint = null): PushSubscription
    {
        $subscription = new PushSubscription;
        $subscription->forceFill([
            'subscribable_type' => $user->getMorphClass(),
            'subscribable_id' => $user->id,
            'endpoint' => $endpoint ?? 'https://push.example.com/'.Str::random(16),
            'public_key' => 'p256dh-key',
            'auth_token' => 'auth-token',
            'content_encoding' => 'aes128gcm',
        ])->save();

        return $subscription;
    }

    protected function fakePushSender(?PushSendResult $result = null): object
    {
        $fake = new class($result) implements PushSender
        {
            /** @var array<int, array{user_id: int, payload: PushPayload}> */
            public array $sent = [];

            public function __construct(private readonly ?PushSendResult $result) {}

            public function send(User $user, PushPayload $payload): PushSendResult
            {
                $this->sent[] = ['user_id' => $user->id, 'payload' => $payload];

                return $this->result
                    ?? new PushSendResult(sent: max(1, $user->pushSubscriptions()->count()));
            }
        };

        $this->app->instance(PushSender::class, $fake);

        return $fake;
    }
}
