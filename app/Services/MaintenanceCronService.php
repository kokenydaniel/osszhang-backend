<?php

namespace App\Services;

use App\Services\PushNotifications\DailyPushSummaryService;
use App\Services\UtilityAgent\UtilityAgentService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The single hourly maintenance run triggered by GitHub Actions.
 *
 * It replaces the old every-15-minutes Shopify-only wake-up: one run per
 * hour is enough for the hourly Shopify schedule and for the daily push
 * summary (sent on the first run at/after 08:00 Europe/Budapest). That
 * caps Fly wake-ups at 24/day instead of 96/day on the existing
 * auto-stop 256 MB machine — no always-on worker, no extra machine.
 *
 * The two sections are isolated: a Shopify failure never blocks push,
 * and a push failure never blocks Shopify.
 */
class MaintenanceCronService
{
    public function __construct(
        private readonly ScheduledShopifySyncService $shopifySync,
        private readonly DailyPushSummaryService $dailyPush,
        private readonly ?UtilityAgentService $utilityAgent = null,
    ) {}

    /**
     * @return array{ok: bool, shopify: array, push: array, utility_agent: array}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $ok = true;

        try {
            $shopify = $this->shopifySync->run($now);
            if (($shopify['failed'] ?? 0) > 0) {
                $ok = false;
            }
        } catch (\Throwable $e) {
            $ok = false;
            $shopify = ['status' => 'error'];
            Log::error('maintenance.shopify_failed', ['exception' => $e::class]);
        }

        try {
            $push = $this->dailyPush->run($now);
            if (($push['users_failed'] ?? 0) > 0) {
                $ok = false;
            }
        } catch (\Throwable $e) {
            $ok = false;
            $push = ['status' => 'error'];
            Log::error('maintenance.push_failed', ['exception' => $e::class]);
        }

        // Utility agent: tariff source hash-check + decision tasks +
        // push on new findings only. Same existing hourly endpoint,
        // no new machine or scheduler; Shopify behaviour is unchanged
        // (its own enabled/schedule flags still govern it).
        try {
            $utilityAgent = ($this->utilityAgent ?? app(UtilityAgentService::class))->runCron($now);
            if (($utilityAgent['status'] ?? null) === 'error') {
                $ok = false;
            }
        } catch (\Throwable $e) {
            $ok = false;
            $utilityAgent = ['status' => 'error'];
            Log::error('maintenance.utility_agent_failed', ['exception' => $e::class]);
        }

        return [
            'ok' => $ok,
            'shopify' => $shopify,
            'push' => $push,
            'utility_agent' => $utilityAgent,
        ];
    }
}
