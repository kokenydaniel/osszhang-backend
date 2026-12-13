<?php

namespace App\Services\PushNotifications;

use App\Models\PushSubscription;
use App\Models\User;
use App\Models\UserPushPreference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PushNotificationService
{
    public function __construct(
        private readonly PushSender $sender,
    ) {}

    /**
     * Push is usable only when the full VAPID triple is present. The
     * private key is never exposed; the public key is only handed out
     * when sending would actually work.
     */
    public function isConfigured(): bool
    {
        return filled(config('webpush.vapid.public_key'))
            && filled(config('webpush.vapid.private_key'))
            && filled(config('webpush.vapid.subject'));
    }

    public function vapidPublicKey(): ?string
    {
        return $this->isConfigured()
            ? (string) config('webpush.vapid.public_key')
            : null;
    }

    /**
     * @return array{configured: bool, vapid_public_key: ?string, preferences: array, subscription_count: int}
     */
    public function configFor(User $user): array
    {
        return [
            'configured' => $this->isConfigured(),
            'vapid_public_key' => $this->vapidPublicKey(),
            'preferences' => $this->preferencesFor($user),
            'subscription_count' => $this->subscriptionCount($user),
        ];
    }

    /**
     * @return array{enabled: bool, budget: bool, utilities: bool, meters: bool, debts: bool, insurance: bool}
     */
    public function preferencesFor(User $user): array
    {
        // Query fresh: a cached (possibly null) relation must not hide
        // preferences written earlier in the same process/request cycle.
        $preference = UserPushPreference::query()->where('user_id', $user->id)->first();

        return $preference
            ? $preference->toPreferencesArray()
            : UserPushPreference::defaults();
    }

    /**
     * @param  array{enabled: bool, budget: bool, utilities: bool, meters: bool, debts: bool, insurance: bool}  $preferences
     * @return array{enabled: bool, budget: bool, utilities: bool, meters: bool, debts: bool, insurance: bool}
     */
    public function updatePreferences(User $user, array $preferences): array
    {
        // Backward/forward compatible partial category updates: omitted
        // categories keep their stored value, or the default for a new row.
        $current = $this->preferencesFor($user);
        $values = ['enabled' => (bool) $preferences['enabled']];
        foreach (UserPushPreference::CATEGORIES as $category) {
            $values[$category] = array_key_exists($category, $preferences)
                ? (bool) $preferences[$category]
                : (bool) ($current[$category] ?? true);
        }

        $preference = UserPushPreference::query()->updateOrCreate(
            ['user_id' => $user->id],
            $values,
        );

        $user->setRelation('pushPreference', $preference);

        return $preference->toPreferencesArray();
    }

    public function subscriptionCount(User $user): int
    {
        return $user->pushSubscriptions()->count();
    }

    /**
     * Upsert a browser subscription for this user and switch push on.
     * An endpoint identifies one browser/device; if it was previously
     * registered to another account on the same device, it moves to the
     * account that just subscribed (the old account keeps its other
     * devices). Category preferences keep their stored values; a brand
     * new preference row starts with every category on.
     *
     * @return array{preferences: array, subscription_count: int}
     */
    public function subscribe(User $user, string $endpoint, string $publicKey, string $authToken, ?string $contentEncoding, ?string $userAgent): array
    {
        DB::transaction(function () use ($user, $endpoint, $publicKey, $authToken, $contentEncoding, $userAgent) {
            $subscription = PushSubscription::query()
                ->where('endpoint', $endpoint)
                ->lockForUpdate()
                ->first() ?? new PushSubscription;

            $previousOwnerId = $subscription->exists
                && $subscription->subscribable_type === $user->getMorphClass()
                && (int) $subscription->subscribable_id !== (int) $user->getKey()
                    ? (int) $subscription->subscribable_id
                    : null;

            $subscription->forceFill([
                'subscribable_type' => $user->getMorphClass(),
                'subscribable_id' => $user->getKey(),
                'endpoint' => $endpoint,
                'public_key' => $publicKey,
                'auth_token' => $authToken,
                'content_encoding' => $contentEncoding,
                'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 512) : null,
            ])->save();

            $preference = UserPushPreference::query()->firstOrNew(['user_id' => $user->id]);
            if (! $preference->exists) {
                $preference->fill(UserPushPreference::defaults());
            }
            $preference->enabled = true;
            $preference->save();

            $user->setRelation('pushPreference', $preference);

            // If the endpoint moved from another account and that was
            // their last device, switch their push off as well.
            if ($previousOwnerId !== null
                && PushSubscription::query()
                    ->where('subscribable_type', $user->getMorphClass())
                    ->where('subscribable_id', $previousOwnerId)
                    ->doesntExist()) {
                UserPushPreference::query()
                    ->where('user_id', $previousOwnerId)
                    ->update(['enabled' => false]);
            }
        });

        return [
            'preferences' => $this->preferencesFor($user),
            'subscription_count' => $this->subscriptionCount($user),
        ];
    }

    /**
     * Delete one of the user's own subscriptions. Endpoints belonging to
     * someone else are left untouched. When the last device goes away,
     * push switches itself off.
     *
     * @return array{preferences: array, subscription_count: int}
     */
    public function unsubscribe(User $user, string $endpoint): array
    {
        DB::transaction(function () use ($user, $endpoint) {
            $user->pushSubscriptions()->where('endpoint', $endpoint)->delete();

            if ($this->subscriptionCount($user) === 0) {
                $preference = UserPushPreference::query()->where('user_id', $user->id)->first();
                if ($preference && $preference->enabled) {
                    $preference->enabled = false;
                    $preference->save();
                    $user->setRelation('pushPreference', $preference);
                }
            }
        });

        return [
            'preferences' => $this->preferencesFor($user),
            'subscription_count' => $this->subscriptionCount($user),
        ];
    }

    /**
     * Send a test notification to the current user's devices only.
     *
     * @return array{sent: int, failed: int, subscription_count: int}
     */
    public function sendTest(User $user): array
    {
        if (! $this->isConfigured()) {
            throw new PushNotificationException(
                'push_not_configured',
                'A push értesítések nincsenek beállítva a szerveren.',
                503,
            );
        }

        $preferences = $this->preferencesFor($user);
        if (! $preferences['enabled']) {
            throw new PushNotificationException(
                'push_disabled',
                'A push értesítések ki vannak kapcsolva ehhez a fiókhoz.',
            );
        }

        $subscriptionCount = $this->subscriptionCount($user);
        if ($subscriptionCount === 0) {
            throw new PushNotificationException(
                'push_no_subscription',
                'Nincs regisztrált eszköz ehhez a fiókhoz. Kapcsold be az értesítéseket ezen az eszközön.',
            );
        }

        try {
            $result = $this->sender->send($user, new PushPayload(
                title: 'Összhang – tesztértesítés',
                body: 'A push értesítések működnek ezen az eszközön.',
                url: (string) config('push_notifications.urls.settings', '/settings'),
                tag: 'osszhang-test',
                data: ['type' => 'test'],
            ));
        } catch (\Throwable $e) {
            Log::warning('push.test_send_failed', [
                'user_id' => $user->id,
                'exception' => $e::class,
            ]);

            throw new PushNotificationException(
                'push_send_failed',
                'A tesztértesítést nem sikerült elküldeni. Ellenőrizd a szerver push beállításait.',
                502,
            );
        }

        if ($result->sent === 0) {
            throw new PushNotificationException(
                'push_send_failed',
                'A tesztértesítést nem sikerült elküldeni egyik eszközre sem.',
                502,
            );
        }

        return [
            'sent' => $result->sent,
            'failed' => $result->failed,
            'subscription_count' => $this->subscriptionCount($user),
        ];
    }
}
