<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Meter;
use App\Models\MeterReading;
use App\Models\PushNotificationDelivery;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Services\PushNotifications\DailyPushSummaryService;
use App\Services\PushNotifications\DeadlineReminderService;
use App\Services\ShopifyImportService;
use App\Services\TransactionSensitiveData;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class DeadlinePushRemindersTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPush();
        config(['services.cron.secret' => 'test-cron-secret']);
        $this->today = CarbonImmutable::parse('2026-12-13', 'Europe/Budapest');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    private function preferences(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true,
            'budget' => true,
            'utilities' => true,
            'meters' => true,
            'debts' => true,
            'insurance' => true,
        ], $overrides);
    }

    private function reminders(User $user, ?CarbonImmutable $today = null, array $preferences = []): array
    {
        return app(DeadlineReminderService::class)->remindersFor(
            $user,
            $this->preferences($preferences),
            $today ?? $this->today,
        );
    }

    private function makeTransaction(Household $household, array $overrides = []): Transaction
    {
        return Transaction::create(array_merge([
            'household_id' => $household->id,
            'user_id' => $household->users()->value('id'),
            'wallet_id' => null,
            'type' => 'expense',
            'description' => 'Lakáshitel',
            'category' => 'Hitel',
            'amount' => 185000,
            'currency' => 'HUF',
            'due_date' => '2026-12-16',
            'paid_date' => null,
            'is_budget' => true,
            'is_reserve' => false,
        ], $overrides));
    }

    private function makeUtility(Household $household, array $overrides = []): Utility
    {
        return Utility::create(array_merge([
            'household_id' => $household->id,
            'type' => 'Áram',
            'total' => 18450,
            'due_date' => '2026-12-13',
            'paid_date' => null,
            'split_rule' => 'shared',
        ], $overrides));
    }

    private function makeMeter(Household $household, string $name = 'Villanyóra'): Meter
    {
        return Meter::create([
            'household_id' => $household->id,
            'name' => $name,
            'icon' => '📊',
            'unit' => 'kWh',
            'location' => 'Otthon',
        ]);
    }

    public function test_exact_timing_buckets_paid_exclusion_and_detailed_text(): void
    {
        $household = $this->makeHousehold([
            'meters_settings' => ['reading_reminder_day' => 13],
        ]);
        $user = $this->makeUser($household);

        $this->makeTransaction($household); // due in exactly 3 days
        $this->makeTransaction($household, [
            'description' => 'Tartalék', 'amount' => 10000.50,
            'due_date' => '2026-12-13', 'is_reserve' => true,
        ]);
        $this->makeTransaction($household, [
            'description' => 'Kifizetett', 'due_date' => '2026-12-13',
            'paid_date' => '2026-12-12',
        ]);
        $this->makeTransaction($household, [
            'description' => 'Bevétel', 'type' => 'income',
            'due_date' => '2026-12-13',
        ]);
        $this->makeTransaction($household, [
            'description' => 'Két nap múlva', 'due_date' => '2026-12-15',
        ]);
        $this->makeUtility($household, [
            'type' => 'Gáz', 'total' => 22300, 'due_date' => '2026-12-12',
        ]);
        $this->makeUtility($household, [
            'type' => 'Kifizetett rezsi', 'due_date' => '2026-12-12',
            'paid_date' => '2026-12-12',
        ]);
        $this->makeMeter($household);

        $reminders = $this->reminders($user);

        $this->assertSame(
            ['upcoming_3', 'due_today', 'overdue_1'],
            array_keys($reminders),
        );
        $this->assertSame(
            'Összhang – 3 nap múlva esedékes',
            $reminders['upcoming_3']['payload']->title,
        );
        $this->assertSame(
            'Lakáshitel: 185 000 Ft',
            $reminders['upcoming_3']['payload']->body,
        );
        $this->assertSame('/budget', $reminders['upcoming_3']['payload']->url);

        $this->assertSame('Összhang – ma esedékes', $reminders['due_today']['payload']->title);
        $this->assertSame(
            'Tartalék: 10 000,5 Ft · Villanyóra leolvasása',
            $reminders['due_today']['payload']->body,
        );
        $this->assertSame('/', $reminders['due_today']['payload']->url);

        $this->assertSame('Összhang – lejárt határidő', $reminders['overdue_1']['payload']->title);
        $this->assertSame('Gáz: 22 300 Ft', $reminders['overdue_1']['payload']->body);
        $this->assertSame('/utilities', $reminders['overdue_1']['payload']->url);
    }

    public function test_budget_encrypted_name_amount_and_currency_formatting(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);

        $encrypted = $this->makeTransaction($household, [
            'description' => '—', 'category' => '—', 'amount' => 0,
            'currency' => 'EUR', 'due_date' => '2026-12-13',
        ]);
        app(TransactionSensitiveData::class)->persistSensitive($encrypted, $household, [
            'description' => 'Titkosított tétel',
            'category' => 'Kategória',
            'amount' => 1234.50,
            'subItems' => [],
        ]);
        $encrypted->save();

        $this->makeTransaction($household, [
            'description' => '—', 'category' => 'Előfizetés',
            'amount' => 19.99, 'currency' => 'USD', 'due_date' => '2026-12-13',
        ]);
        $this->makeTransaction($household, [
            'description' => '', 'category' => '—',
            'amount' => 0, 'currency' => 'GBP', 'due_date' => '2026-12-13',
        ]);

        $body = $this->reminders($user)['due_today']['payload']->body;

        $this->assertSame(
            'Titkosított tétel: 1 234,5 € · Előfizetés: $19,99 · további 1 tétel',
            $body,
        );
    }

    public function test_grouping_order_truncation_and_single_category_url(): void
    {
        $household = $this->makeHousehold([
            'meters_settings' => ['reading_reminder_day' => 13],
        ]);
        $user = $this->makeUser($household);

        $this->makeMeter($household, 'Vízóra');
        $this->makeUtility($household);
        $this->makeTransaction($household, ['due_date' => '2026-12-13']);
        $this->makeTransaction($household, [
            'description' => 'Internet', 'amount' => 8990, 'due_date' => '2026-12-13',
        ]);

        $reminder = $this->reminders($user)['due_today'];
        $this->assertSame(
            ['budget' => 2, 'utilities' => 1, 'meters' => 1],
            $reminder['counts'],
        );
        $this->assertSame(
            'Lakáshitel: 185 000 Ft · Internet: 8 990 Ft · további 2 tétel',
            $reminder['payload']->body,
        );
        $this->assertSame('/', $reminder['payload']->url);

        $metersOnly = $this->reminders($user, preferences: [
            'budget' => false, 'utilities' => false,
        ])['due_today'];
        $this->assertSame('Vízóra leolvasása', $metersOnly['payload']->body);
        $this->assertSame('/meters', $metersOnly['payload']->url);
    }

    public function test_meter_deadline_across_month_boundary_and_reading_exclusion(): void
    {
        $household = $this->makeHousehold([
            'meters_settings' => ['reading_reminder_day' => 2],
        ]);
        $user = $this->makeUser($household);
        $missingJanuary = $this->makeMeter($household, 'Villanyóra');
        $hasJanuary = $this->makeMeter($household, 'Gázóra leolvasása');

        MeterReading::create([
            'meter_id' => $missingJanuary->id, 'date' => '2026-12-02',
            'month' => 12, 'year' => 2026, 'value' => 100, 'consumption' => 0,
        ]);
        MeterReading::create([
            'meter_id' => $hasJanuary->id, 'date' => '2027-01-01',
            'month' => 1, 'year' => 2027, 'value' => 200, 'consumption' => 0,
        ]);

        // 30 Dec + 3 days = 2 Jan, so the January reading is what matters.
        $reminders = $this->reminders(
            $user,
            CarbonImmutable::parse('2026-12-30', 'Europe/Budapest'),
        );

        $this->assertArrayHasKey('upcoming_3', $reminders);
        $this->assertSame('2027-01-02', $reminders['upcoming_3']['deadline_date']);
        $this->assertSame(
            'Villanyóra leolvasása',
            $reminders['upcoming_3']['payload']->body,
        );

        $household->update(['meters_settings' => ['reading_reminder_day' => 0]]);
        $this->assertSame([], $this->reminders(
            $user->fresh(),
            CarbonImmutable::parse('2026-12-30', 'Europe/Budapest'),
        ));
    }

    public function test_daily_service_sends_buckets_separately_and_dedupes_counts_only(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->enablePush($user, ['budget' => true]);
        $this->addSubscription($user);
        $this->makeTransaction($household, ['due_date' => '2026-12-16']);
        $this->makeUtility($household, ['due_date' => '2026-12-13']);
        $this->makeUtility($household, [
            'type' => 'Víz', 'total' => 9750, 'due_date' => '2026-12-12',
        ]);
        $fake = $this->fakePushSender();
        $daily = app(DailyPushSummaryService::class);
        $now = CarbonImmutable::parse('2026-12-13 08:07:00', 'Europe/Budapest');

        $stats = $daily->run($now);
        $this->assertSame(3, $stats['sent']);
        $this->assertCount(3, $fake->sent);
        $this->assertSame(
            [
                'Összhang – 3 nap múlva esedékes',
                'Összhang – ma esedékes',
                'Összhang – lejárt határidő',
            ],
            array_map(fn ($sent) => $sent['payload']->title, $fake->sent),
        );
        $this->assertSame(3, PushNotificationDelivery::count());
        $stored = PushNotificationDelivery::query()
            ->orderBy('summary_type')
            ->get()
            ->map(fn ($delivery) => [$delivery->summary_type, $delivery->categories])
            ->all();
        $this->assertSame([
            ['deadline_due_today', ['utilities' => 1]],
            ['deadline_overdue_1', ['utilities' => 1]],
            ['deadline_upcoming_3', ['budget' => 1]],
        ], $stored);
        $this->assertStringNotContainsString('Lakáshitel', json_encode($stored));
        $this->assertStringNotContainsString('185000', json_encode($stored));

        $stats = $daily->run($now->addHour());
        $this->assertSame(0, $stats['sent']);
        $this->assertSame(1, $stats['skipped']);
        $this->assertCount(3, $fake->sent);
    }

    public function test_push_reminders_cron_requires_secret_and_never_runs_shopify(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->enablePush($user, ['budget' => true]);
        $this->addSubscription($user);
        $this->makeUtility($household, ['due_date' => '2026-12-13']);
        $fake = $this->fakePushSender();
        CarbonImmutable::setTestNow(
            CarbonImmutable::parse('2026-12-13 08:07:00', 'Europe/Budapest'),
        );

        $shopify = Mockery::mock(ShopifyImportService::class);
        $shopify->shouldNotReceive('import');
        $this->app->instance(ShopifyImportService::class, $shopify);

        $this->postJson('/api/cron/push-reminders')->assertUnauthorized();
        $this->postJson('/api/cron/push-reminders', [], ['X-Cron-Secret' => 'wrong'])
            ->assertUnauthorized();

        $this->postJson('/api/cron/push-reminders', [], ['X-Cron-Secret' => 'test-cron-secret'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('push.sent', 1);

        $this->assertCount(1, $fake->sent);
        $this->assertSame('Áram: 18 450 Ft', $fake->sent[0]['payload']->body);
    }
}
