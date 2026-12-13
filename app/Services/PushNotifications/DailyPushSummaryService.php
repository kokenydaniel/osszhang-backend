<?php

namespace App\Services\PushNotifications;

use App\Models\PushNotificationDelivery;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Sends exact-date deadline reminders. It no-ops before the local send
 * hour and dedupes per user + local date + timing bucket through
 * push_notification_deliveries, so repeated/retried cron runs cannot
 * double-send. Debts and insurance are intentionally not scheduled here.
 */
class DailyPushSummaryService
{
    public function __construct(
        private readonly PushNotificationService $push,
        private readonly DeadlineReminderService $reminders,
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
                        Log::warning('push.deadline_reminder_user_failed', [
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
        $reminders = $this->reminders->remindersFor($user, $preferences, $today);

        if ($reminders === []) {
            // No claim row: if something is added later today, a later
            // run can still send today's reminder.
            $stats['skipped']++;

            return;
        }

        $sentAny = false;
        $failedAny = false;
        foreach ($reminders as $reminder) {
            $delivery = $this->claim(
                $user,
                $today,
                $reminder['delivery_type'],
                $reminder['counts'],
            );
            if ($delivery === null) {
                continue;
            }

            $result = $this->sender->send($user, $reminder['payload']);

            if ($result->sent === 0) {
                // Nothing reached any device: release this bucket's claim
                // so the next run retries today instead of losing it.
                $delivery->delete();
                $stats['failed'] += max(1, $result->failed);
                $failedAny = true;

                continue;
            }

            $delivery->forceFill([
                'status' => PushNotificationDelivery::STATUS_SENT,
                'subscription_count' => $result->attempted(),
                'sent_count' => $result->sent,
                'failed_count' => $result->failed,
                'sent_at' => now(),
            ])->save();

            $sentAny = true;
            $stats['sent'] += $result->sent;
            $stats['failed'] += $result->failed;
        }

        if ($failedAny) {
            $stats['users_failed']++;
        }
        if (! $sentAny && ! $failedAny) {
            $stats['skipped']++;
        }
    }

    /**
     * Atomically claim today's timing bucket for the user. Returns null
     * when a previous run already claimed/sent it (unique constraint).
     * Only category counts are stored, never names or amounts.
     *
     * @param  array<string, int>  $counts
     */
    private function claim(
        User $user,
        CarbonImmutable $today,
        string $deliveryType,
        array $counts,
    ): ?PushNotificationDelivery {
        try {
            return PushNotificationDelivery::query()->create([
                'user_id' => $user->id,
                'local_date' => $today->toDateString(),
                'summary_type' => $deliveryType,
                'status' => PushNotificationDelivery::STATUS_SENDING,
                'categories' => array_filter($counts, fn ($count) => $count > 0),
            ]);
        } catch (QueryException $e) {
            $alreadyClaimed = PushNotificationDelivery::query()
                ->where('user_id', $user->id)
                ->whereDate('local_date', $today->toDateString())
                ->where('summary_type', $deliveryType)
                ->exists();
            if ($alreadyClaimed) {
                return null;
            }

            throw $e;
        }
    }
}
