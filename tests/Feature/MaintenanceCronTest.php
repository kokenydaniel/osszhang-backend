<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\PushNotificationDelivery;
use App\Models\Utility;
use App\Services\MaintenanceCronService;
use App\Services\PushNotifications\DailyPushSummaryService;
use App\Services\PushNotifications\PushSendResult;
use App\Services\ScheduledShopifySyncService;
use App\Services\ShopifyImportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class MaintenanceCronTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPush();
        config(['services.cron.secret' => 'test-cron-secret']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function shopifyHousehold(string $schedule, ?string $lastSyncedAt): Household
    {
        $household = $this->makeHousehold([
            'shopify_import_enabled' => true,
            'shopify_shop_url' => 'https://example.myshopify.com',
            'shopify_access_token' => 'shpat_test',
        ]);
        $settings = $household->resolvedBusinessSettings();
        $settings['shopify_sync_schedule'] = $schedule;
        $settings['shopify_last_synced_at'] = $lastSyncedAt;
        $household->business_settings = $settings;
        $household->saveQuietly();
        $this->makeUser($household);

        return $household->fresh();
    }

    private function mockShopifyImport(callable $expectation): void
    {
        $mock = Mockery::mock(ShopifyImportService::class);
        $expectation($mock);
        $this->app->instance(ShopifyImportService::class, $mock);
    }

    public function test_maintenance_requires_cron_secret(): void
    {
        $this->postJson('/api/cron/maintenance')->assertUnauthorized();
        $this->postJson('/api/cron/maintenance', [], ['X-Cron-Secret' => 'wrong'])
            ->assertUnauthorized();

        config(['services.cron.secret' => null]);
        $this->postJson('/api/cron/maintenance', [], ['X-Cron-Secret' => 'anything'])
            ->assertStatus(503);
    }

    public function test_maintenance_runs_and_reports_ok(): void
    {
        $this->fakePushSender();

        $this->postJson('/api/cron/maintenance', [], ['X-Cron-Secret' => 'test-cron-secret'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure(['ok', 'shopify', 'push']);
    }

    public function test_legacy_shopify_sync_endpoint_stays_compatible(): void
    {
        $this->mockShopifyImport(fn ($mock) => $mock->shouldNotReceive('import'));

        $this->postJson('/api/cron/shopify-sync', [], ['X-Cron-Secret' => 'test-cron-secret'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonStructure(['ok', 'output']);
    }

    public function test_shopify_intervals_are_respected(): void
    {
        $now = CarbonImmutable::parse('2026-12-13 11:07:05', 'UTC');

        $hourlyDue = $this->shopifyHousehold('hourly', '2026-12-13T10:07:40+00:00');
        $this->shopifyHousehold('hourly', '2026-12-13T10:37:05+00:00'); // not due
        $this->shopifyHousehold('off', null);                            // off
        $sixHourDue = $this->shopifyHousehold('every_6_hours', '2026-12-13T04:00:00+00:00');
        $dailyNotDue = $this->shopifyHousehold('daily', '2026-12-13T04:00:00+00:00');

        $this->mockShopifyImport(function ($mock) {
            $mock->shouldReceive('import')->twice()
                ->andReturn(['success' => true]);
        });

        $stats = app(ScheduledShopifySyncService::class)->run($now);

        $this->assertSame(2, $stats['synced']);
        $this->assertSame(0, $stats['failed']);
        $this->assertSame(3, $stats['skipped']);
        $this->assertSame(
            $now->toIso8601String(),
            $hourlyDue->fresh()->resolvedBusinessSettings()['shopify_last_synced_at'],
        );
        $this->assertSame(
            $now->toIso8601String(),
            $sixHourDue->fresh()->resolvedBusinessSettings()['shopify_last_synced_at'],
        );
        $this->assertSame(
            '2026-12-13T04:00:00+00:00',
            $dailyNotDue->fresh()->resolvedBusinessSettings()['shopify_last_synced_at'],
        );
    }

    public function test_shopify_failure_does_not_block_other_households_or_push(): void
    {
        $now = CarbonImmutable::parse('2026-12-13 08:07:00', 'Europe/Budapest');

        $failing = $this->shopifyHousehold('hourly', null);
        $succeeding = $this->shopifyHousehold('hourly', null);

        // Push recipient in the succeeding household with a due bill.
        $pushUser = $succeeding->users()->first();
        $this->enablePush($pushUser);
        $this->addSubscription($pushUser);
        Utility::create([
            'household_id' => $succeeding->id, 'type' => 'Villany', 'total' => 1000,
            'due_date' => '2026-12-13', 'paid_date' => null, 'split_rule' => 'shared',
        ]);
        $fake = $this->fakePushSender();

        $this->mockShopifyImport(function ($mock) use ($failing) {
            $mock->shouldReceive('import')
                ->andReturnUsing(fn ($user) => $user->household_id === $failing->id
                    ? ['success' => false, 'status' => 401]
                    : ['success' => true]);
        });

        $result = app(MaintenanceCronService::class)->run($now);

        $this->assertFalse($result['ok']);
        $this->assertSame(1, $result['shopify']['failed']);
        $this->assertSame(1, $result['shopify']['synced']);
        // Failed household keeps its old last-synced so it retries next hour.
        $this->assertNull($failing->fresh()->resolvedBusinessSettings()['shopify_last_synced_at']);
        // Push still went out.
        $this->assertCount(1, $fake->sent);
        $this->assertSame(1, $result['push']['sent']);
    }

    public function test_daily_summary_time_gate_timezone_and_dedupe(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->enablePush($user);
        $this->addSubscription($user);
        Utility::create([
            'household_id' => $household->id, 'type' => 'Villany', 'total' => 1000,
            'due_date' => '2026-12-13', 'paid_date' => null, 'split_rule' => 'shared',
        ]);
        $fake = $this->fakePushSender();
        $daily = app(DailyPushSummaryService::class);

        // 06:07 UTC = 07:07 in Budapest (winter): too early.
        $stats = $daily->run(CarbonImmutable::parse('2026-12-13 06:07:00', 'UTC'));
        $this->assertSame('before_send_hour', $stats['status']);
        $this->assertCount(0, $fake->sent);

        // 07:07 UTC = 08:07 Budapest: sends.
        $stats = $daily->run(CarbonImmutable::parse('2026-12-13 07:07:00', 'UTC'));
        $this->assertSame(1, $stats['sent']);
        $this->assertCount(1, $fake->sent);
        $this->assertSame('2026-12-13', $fake->sent[0]['payload']->data['date']);

        // Same day again: deduped.
        $stats = $daily->run(CarbonImmutable::parse('2026-12-13 10:07:00', 'UTC'));
        $this->assertSame(0, $stats['sent']);
        $this->assertCount(1, $fake->sent);
        $this->assertSame(1, PushNotificationDelivery::count());

        // Next day: sends again (bill still unpaid/overdue).
        $stats = $daily->run(CarbonImmutable::parse('2026-12-14 07:07:00', 'UTC'));
        $this->assertSame(1, $stats['sent']);
        $this->assertCount(2, $fake->sent);
    }

    public function test_daily_summary_dst_summer_time_gate(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->enablePush($user);
        $this->addSubscription($user);
        Utility::create([
            'household_id' => $household->id, 'type' => 'Villany', 'total' => 1000,
            'due_date' => '2026-07-13', 'paid_date' => null, 'split_rule' => 'shared',
        ]);
        $fake = $this->fakePushSender();
        $daily = app(DailyPushSummaryService::class);

        // 05:07 UTC = 07:07 CEST: too early. 06:07 UTC = 08:07 CEST: sends.
        $this->assertSame(
            'before_send_hour',
            $daily->run(CarbonImmutable::parse('2026-07-13 05:07:00', 'UTC'))['status'],
        );
        $this->assertSame(
            1,
            $daily->run(CarbonImmutable::parse('2026-07-13 06:07:00', 'UTC'))['sent'],
        );
        $this->assertCount(1, $fake->sent);
    }

    public function test_daily_summary_skips_when_nothing_due_and_retries_after_total_failure(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->enablePush($user);
        $this->addSubscription($user);
        $now = CarbonImmutable::parse('2026-12-13 08:07:00', 'Europe/Budapest');

        // Nothing due: no claim row, so a bill added later today can
        // still trigger today's summary on a later run.
        $fake = $this->fakePushSender();
        $stats = app(DailyPushSummaryService::class)->run($now);
        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, PushNotificationDelivery::count());

        Utility::create([
            'household_id' => $household->id, 'type' => 'Villany', 'total' => 1000,
            'due_date' => '2026-12-13', 'paid_date' => null, 'split_rule' => 'shared',
        ]);

        // Total send failure releases the claim for a retry.
        $this->fakePushSender(new PushSendResult(sent: 0, failed: 1));
        $stats = app(DailyPushSummaryService::class)->run($now);
        $this->assertSame(0, $stats['sent']);
        $this->assertSame(1, $stats['users_failed']);
        $this->assertSame(0, PushNotificationDelivery::count());

        $fake = $this->fakePushSender();
        $stats = app(DailyPushSummaryService::class)->run($now->addHour());
        $this->assertSame(1, $stats['sent']);
        $this->assertCount(1, $fake->sent);
    }

    public function test_daily_summary_respects_default_off_and_inactive_users(): void
    {
        $household = $this->makeHousehold();
        $optedOut = $this->makeUser($household);
        $this->addSubscription($optedOut); // device but never enabled

        $inactive = $this->makeUser($household, ['is_active' => false]);
        $this->enablePush($inactive);
        $this->addSubscription($inactive);

        Utility::create([
            'household_id' => $household->id, 'type' => 'Villany', 'total' => 1000,
            'due_date' => '2026-12-13', 'paid_date' => null, 'split_rule' => 'shared',
        ]);
        $fake = $this->fakePushSender();

        $stats = app(DailyPushSummaryService::class)
            ->run(CarbonImmutable::parse('2026-12-13 08:07:00', 'Europe/Budapest'));

        $this->assertSame(0, $stats['eligible']);
        $this->assertCount(0, $fake->sent);
    }
}
