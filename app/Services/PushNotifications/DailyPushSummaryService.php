<?php

namespace App\Services\PushNotifications;

use App\Models\PushNotificationDelivery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Sends the once-a-day summary. Called hourly by the maintenance cron;
 * it no-ops before the local send hour and dedupes per
 * user + local date + summary type through push_notification_deliveries,
 * so repeated/retried cron runs cannot double-send.
 */
class DailyPushSummaryService
{
    public function __construct(
        private readonly PushNotificationService $push,
        private readonly PushSummaryService $summary,
        private readonly PushSender $sender,
    ) {}

    /**
     * @return array{status: string, eligible: int, sent: int, failed: int, skipped: int, users_failed: int}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $timezone = (string) config('push_notifications.timezone', 'Europe/Budapest');
        $localNow = ($now ?? CarbonImmutable::now($timezone))->setTimezone($timezone);
        $today = $localNow->startOfDay();
        $sendHour = (int) config('push_notifications.daily_summary_hour', 8);

        $stats = [
            'status' => 'ok',
            'eligible' => 0,
            'sent' => 0,
            'failed' => 0,
            'skipped' => 0,
            'users_failed' => 0,
        ];

        if ($localNow->hour < $sendHour) {
            $stats['status'] = 'before_send_hour';

            return $stats;
        }

        if (! $this->push->isConfigured()) {
            $stats['status'] = 'not_configured';

            return $stats;
        }

        User::query()
            ->where('is_active', true)
            ->whereNotNull('household_id')
            ->whereHas('pushPreference', fn ($query) => $query->where('enabled', true))
            ->whereHas('pushSubscriptions')
            ->with(['household', 'pushPreference'])
            ->orderBy('id')
            ->chunkById(100, function ($users) use ($today, &$stats) {
                foreach ($users as $user) {
                    $stats['eligible']++;
                    try {
                        $this->sendForUser($user, $today, $stats);
                    } catch (\Throwable $e) {
                        // One user's failure must not block the others.
                        // Log only ids/class — never household details.
                        $stats['users_failed']++;
                        Log::warning('push.daily_summary_user_failed', [
                            'user_id' => $user->id,
                            'exception' => $e::class,
                        ]);
                    }
                }
            });

        return $stats;
    }

    /**
     * @param  array{status: string, eligible: int, sent: int, failed: int, skipped: int, users_failed: int}  $stats
     */
    private function sendForUser(User $user, CarbonImmutable $today, array &$stats): void
    {
        $preferences = $this->push->preferencesFor($user);
        $counts = $this->summary->countsFor($user, $preferences, $today);

        if (! $this->summary->hasAny($counts)) {
            // No claim row: if something becomes due later today, a
            // later hourly run can still send today's summary.
            $stats['skipped']++;

            return;
        }

        $delivery = $this->claim($user, $today, $counts);
        if ($delivery === null) {
            $stats['skipped']++;

            return;
        }

        $result = $this->sender->send($user, $this->summary->payloadFor($counts, $today));

        if ($result->sent === 0) {
            // Nothing reached any device: release the claim so the next
            // hourly run retries today instead of losing the summary.
            $delivery->delete();
            $stats['failed'] += max(1, $result->failed);
            $stats['users_failed']++;

            return;
        }

        $delivery->forceFill([
            'status' => PushNotificationDelivery::STATUS_SENT,
            'subscription_count' => $result->attempted(),
            'sent_count' => $result->sent,
            'failed_count' => $result->failed,
            'sent_at' => now(),
        ])->save();

        $stats['sent'] += $result->sent;
        $stats['failed'] += $result->failed;
    }

    /**
     * Atomically claim today's summary for the user. Returns null when a
     * previous run already claimed/sent it (unique constraint).
     *
     * @param  array<string, int>  $counts
     */
    private function claim(User $user, CarbonImmutable $today, array $counts): ?PushNotificationDelivery
    {
        try {
            return PushNotificationDelivery::query()->create([
                'user_id' => $user->id,
                'local_date' => $today->toDateString(),
                'summary_type' => PushNotificationDelivery::TYPE_DAILY_SUMMARY,
                'status' => PushNotificationDelivery::STATUS_SENDING,
                'categories' => array_filter($counts, fn ($count) => $count > 0),
            ]);
        } catch (QueryException $e) {
            $alreadyClaimed = PushNotificationDelivery::query()
                ->where('user_id', $user->id)
                ->whereDate('local_date', $today->toDateString())
                ->where('summary_type', PushNotificationDelivery::TYPE_DAILY_SUMMARY)
                ->exists();
            if ($alreadyClaimed) {
                return null;
            }

            throw $e;
        }
    }
}
