<?php

namespace App\Services;

use App\Models\Household;
use App\Models\User;
use App\Support\BusinessSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Runs the scheduled Shopify import for every household whose configured
 * interval (off/hourly/every_6_hours/daily) is due.
 *
 * Households are isolated: one household's failure (bad credentials,
 * Shopify outage, exception) is counted and logged by id/class only, and
 * never blocks the remaining households or the push summary that shares
 * the maintenance cron. shopify_last_synced_at is only advanced on
 * success, so a failed household is retried on the next hourly run.
 */
class ScheduledShopifySyncService
{
    public function __construct(
        private readonly ShopifyImportService $importService,
    ) {}

    /**
     * @return array{checked: int, due: int, synced: int, failed: int, skipped: int}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stats = ['checked' => 0, 'due' => 0, 'synced' => 0, 'failed' => 0, 'skipped' => 0];

        Household::query()
            ->where('business_enabled', true)
            ->where('shopify_import_enabled', true)
            ->whereNotNull('shopify_shop_url')
            ->whereNotNull('shopify_access_token')
            ->orderBy('id')
            ->chunkById(50, function ($households) use ($now, &$stats) {
                foreach ($households as $household) {
                    $stats['checked']++;
                    try {
                        $this->syncHousehold($household, $now, $stats);
                    } catch (\Throwable $e) {
                        $stats['failed']++;
                        Log::warning('shopify.scheduled_sync_household_failed', [
                            'household_id' => $household->id,
                            'exception' => $e::class,
                        ]);
                    }
                }
            });

        return $stats;
    }

    /**
     * @param  array{checked: int, due: int, synced: int, failed: int, skipped: int}  $stats
     */
    private function syncHousehold(Household $household, CarbonImmutable $now, array &$stats): void
    {
        $settings = $household->resolvedBusinessSettings();
        $schedule = (string) ($settings['shopify_sync_schedule'] ?? 'off');

        if (! BusinessSettings::isSyncDue($schedule, $settings['shopify_last_synced_at'] ?? null, $now)) {
            $stats['skipped']++;

            return;
        }

        $user = User::query()
            ->where('household_id', $household->id)
            ->where('role', 'admin')
            ->orderBy('id')
            ->first()
            ?? User::query()->where('household_id', $household->id)->orderBy('id')->first();

        if (! $user) {
            $stats['skipped']++;

            return;
        }

        $stats['due']++;
        $result = $this->importService->import($user);

        if (($result['success'] ?? false) !== true) {
            $stats['failed']++;
            Log::warning('shopify.scheduled_sync_failed', [
                'household_id' => $household->id,
                'status' => $result['status'] ?? null,
            ]);

            return;
        }

        $merged = array_merge($settings, [
            'shopify_last_synced_at' => $now->toIso8601String(),
        ]);
        $household->business_settings = BusinessSettings::resolve($merged);
        $household->saveQuietly();
        $stats['synced']++;
    }
}
