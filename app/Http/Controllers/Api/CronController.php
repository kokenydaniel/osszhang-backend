<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Bank\BankSyncService;
use App\Services\MaintenanceCronService;
use App\Services\PushNotifications\DailyPushSummaryService;
use App\Services\UtilityAgent\UtilityAgentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class CronController extends Controller
{
    /**
     * Legacy endpoint, kept compatible: same route, same {ok, output}
     * shape. The hourly GitHub Actions workflow now calls maintenance().
     */
    public function shopifySync(): JsonResponse
    {
        $exitCode = Artisan::call('shopify:sync-scheduled');

        return response()->json([
            'ok' => $exitCode === 0,
            'output' => trim(Artisan::output()),
        ]);
    }

    /**
     * Daily scheduler endpoint (Vercel Cron, morning). Runs the push
     * deadline reminders and the utility agent's tariff-source check +
     * decision-task generation. This deliberately never runs Shopify
     * sync. The two sections are isolated: an agent failure never
     * blocks push reminders, and vice versa.
     */
    public function pushReminders(DailyPushSummaryService $push, UtilityAgentService $utilityAgent): JsonResponse
    {
        $result = $push->run();

        try {
            $agent = $utilityAgent->runCron();
        } catch (\Throwable $e) {
            $agent = ['status' => 'error'];
            Log::error('cron.utility_agent_failed', ['exception' => $e::class]);
        }

        return response()->json([
            'ok' => ($result['status'] ?? null) !== 'error'
                && ($result['users_failed'] ?? 0) === 0
                && ($agent['status'] ?? null) !== 'error',
            'push' => $result,
            'utility_agent' => $agent,
        ]);
    }

    /**
     * Hourly maintenance: due Shopify syncs + the daily push summary.
     * Returns 200 whenever both sections ran (partial household/user
     * failures are reported via ok=false + counters so the workflow can
     * fail visibly without curl retrying a half-completed run); 500 only
     * when a whole section blew up.
     */
    /**
     * Daily Bank balance sync + consent-expiry push reminders. Counters
     * only in the response (never amounts). not_configured is a normal
     * 200 state until the Enable Banking secrets are set; per-connection
     * failures flip ok=false without failing the whole run.
     */
    public function bankSync(BankSyncService $bank): JsonResponse
    {
        $result = $bank->runCron();

        return response()->json([
            'ok' => ($result['failed'] ?? 0) === 0,
            'bank' => $result,
        ]);
    }

    public function maintenance(MaintenanceCronService $maintenance): JsonResponse
    {
        $result = $maintenance->run();

        $sectionError = ($result['shopify']['status'] ?? null) === 'error'
            || ($result['push']['status'] ?? null) === 'error'
            || ($result['utility_agent']['status'] ?? null) === 'error';

        return response()->json($result, $sectionError ? 500 : 200);
    }
}
