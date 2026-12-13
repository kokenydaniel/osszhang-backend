<?php

namespace Tests\Feature;

use App\Models\Debt;
use App\Models\Household;
use App\Models\InsurancePolicy;
use App\Models\Meter;
use App\Models\MeterReading;
use App\Models\User;
use App\Models\Utility;
use App\Models\Wallet;
use App\Services\EncryptedRecordService;
use App\Services\PushNotifications\PushSummaryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class PushSummaryServiceTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPush();
        $this->today = CarbonImmutable::parse('2026-12-13', 'Europe/Budapest');
    }

    private function counts(User $user, array $preferences = []): array
    {
        return app(PushSummaryService::class)->countsFor($user, array_merge([
            'enabled' => true, 'utilities' => true, 'meters' => true,
            'debts' => true, 'insurance' => true,
        ], $preferences), $this->today);
    }

    private function makeUtility(Household $household, string $dueDate, ?string $paidDate = null): Utility
    {
        return Utility::create([
            'household_id' => $household->id,
            'type' => 'Villany',
            'total' => 12345,
            'due_date' => $dueDate,
            'paid_date' => $paidDate,
            'split_rule' => 'shared',
        ]);
    }

    private function makeMeter(Household $household, ?array $reading = null): Meter
    {
        $meter = Meter::create([
            'household_id' => $household->id,
            'name' => 'Villanyóra',
            'icon' => '📊',
            'unit' => 'kWh',
            'location' => 'Otthon',
        ]);
        if ($reading !== null) {
            MeterReading::create(array_merge([
                'meter_id' => $meter->id,
                'date' => '2026-12-10',
                'month' => 12,
                'year' => 2026,
                'value' => 100,
                'consumption' => 0,
            ], $reading));
        }

        return $meter;
    }

    private function sharedWallet(Household $household): Wallet
    {
        return Wallet::query()
            ->where('household_id', $household->id)
            ->where('is_shared', true)
            ->firstOrFail();
    }

    private function makeDebt(Household $household, array $overrides = [], ?Wallet $wallet = null): Debt
    {
        return Debt::create(array_merge([
            'household_id' => $household->id,
            'wallet_id' => ($wallet ?? $this->sharedWallet($household))->id,
            'name' => 'Lakáshitel',
            'target_amount' => 1000000,
            'paid_amount' => 100000,
            'due_day' => 15,
            'status' => 'Még fizetendő',
        ], $overrides));
    }

    public function test_counts_all_categories_and_payload_has_no_sensitive_details(): void
    {
        $household = $this->makeHousehold([
            'meters_settings' => ['reading_reminder_day' => 5],
            'debts_settings' => ['reminder_days_before' => 3],
            'insurance_settings' => ['reminder_days_before' => 30],
        ]);
        $user = $this->makeUser($household);

        $this->makeUtility($household, '2026-12-10');          // overdue
        $this->makeUtility($household, '2026-12-16');          // today + 3
        $this->makeUtility($household, '2026-12-17');          // today + 4: no
        $this->makeUtility($household, '2026-12-14', '2026-12-13'); // paid: no
        $this->makeMeter($household);                          // missing reading
        $this->makeMeter($household, []);                      // has reading
        $this->makeDebt($household);                           // due day 15, within 3
        InsurancePolicy::create([
            'household_id' => $household->id, 'name' => 'Lakásbiztosítás',
            'renewal_date' => '2027-01-05', 'is_active' => true,
        ]);

        $counts = $this->counts($user);
        $this->assertSame(
            ['utilities' => 2, 'meters' => 1, 'debts' => 1, 'insurance' => 1],
            $counts,
        );

        $payload = app(PushSummaryService::class)->payloadFor($counts, $this->today);
        $this->assertSame('/', $payload->url); // several categories -> dashboard
        $this->assertStringContainsString('Rezsi: 2', $payload->body);
        $this->assertStringNotContainsString('12345', $payload->body);
        $this->assertStringNotContainsString('Lakáshitel', $payload->body);
        $this->assertStringNotContainsString('Lakásbiztosítás', $payload->body);
        $this->assertStringNotContainsString('Villanyóra', $payload->body);
    }

    public function test_single_category_payload_deep_links_to_module(): void
    {
        $payload = app(PushSummaryService::class)->payloadFor(
            ['utilities' => 0, 'meters' => 2, 'debts' => 0, 'insurance' => 0],
            $this->today,
        );

        $this->assertSame('/meters', $payload->url);
        $this->assertSame('Közműórák: 2', $payload->body);
    }

    public function test_disabled_preference_or_category_counts_nothing(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->makeUtility($household, '2026-12-13');

        $this->assertSame(0, $this->counts($user, ['enabled' => false])['utilities']);
        $this->assertSame(0, $this->counts($user, ['utilities' => false])['utilities']);
        $this->assertSame(1, $this->counts($user)['utilities']);
    }

    public function test_household_module_switch_and_user_permission_are_respected(): void
    {
        $household = $this->makeHousehold(['utilities_enabled' => false]);
        $admin = $this->makeUser($household);
        $this->makeUtility($household, '2026-12-13');
        $this->assertSame(0, $this->counts($admin)['utilities']);

        $household->update(['utilities_enabled' => true]);
        $memberWithoutPermission = $this->makeUser($household, [
            'role' => 'member', 'permissions' => ['budget'],
        ]);
        $memberWithPermission = $this->makeUser($household, [
            'role' => 'member', 'permissions' => ['budget', 'utilities'],
        ]);

        $this->assertSame(0, $this->counts($memberWithoutPermission->fresh())['utilities']);
        $this->assertSame(1, $this->counts($memberWithPermission->fresh())['utilities']);
        $this->assertSame(1, $this->counts($admin->fresh())['utilities']);
    }

    public function test_meter_reminder_day_rules(): void
    {
        $household = $this->makeHousehold([
            'meters_settings' => ['reading_reminder_day' => 20],
        ]);
        $user = $this->makeUser($household);
        $this->makeMeter($household);
        $this->makeMeter($household, ['date' => '2026-11-10', 'month' => 11]); // last month only

        // Reminder day not reached yet (today is the 13th).
        $this->assertSame(0, $this->counts($user)['meters']);

        $household->update(['meters_settings' => ['reading_reminder_day' => 13]]);
        $this->assertSame(2, $this->counts($user->fresh())['meters']);

        // 0 disables the reminder.
        $household->update(['meters_settings' => ['reading_reminder_day' => 0]]);
        $this->assertSame(0, $this->counts($user->fresh())['meters']);
    }

    public function test_debt_window_paid_month_and_fully_paid_rules(): void
    {
        $household = $this->makeHousehold([
            'debts_settings' => ['reminder_days_before' => 3],
        ]);
        $user = $this->makeUser($household);

        $this->makeDebt($household, ['due_day' => 16]);  // in 3 days: yes
        $this->makeDebt($household, ['due_day' => 17]);  // in 4 days: no
        $this->makeDebt($household, ['due_day' => 13, 'paid_amount' => 1000000]); // paid off: no

        $paidThisMonth = $this->makeDebt($household, ['due_day' => 14]);
        $crypto = app(EncryptedRecordService::class);
        $resolved = $crypto->debtResolved($paidThisMonth, $household);
        $resolved['paid_installment_months'] = ['2026-12'];
        $crypto->persistDebt($paidThisMonth, $household, $resolved);
        $paidThisMonth->save();

        $this->assertSame(1, $this->counts($user)['debts']);
    }

    public function test_debt_due_day_from_encrypted_payload_and_private_wallet_scope(): void
    {
        $household = $this->makeHousehold([
            'debts_settings' => ['reminder_days_before' => 3],
        ]);
        $user = $this->makeUser($household);
        $other = $this->makeUser($household, ['role' => 'member']);

        // Encrypted debt: columns are masked (due_day null), real due day
        // only exists inside encrypted_payload.
        $debt = $this->makeDebt($household, ['due_day' => null]);
        $crypto = app(EncryptedRecordService::class);
        $crypto->persistDebt($debt, $household, [
            'name' => 'Titkos hitel',
            'target_amount' => 500000,
            'paid_amount' => 0,
            'due_day' => 15,
            'status' => 'Még fizetendő',
        ]);
        $debt->save();
        $this->assertNull($debt->fresh()->due_day);

        // Debt in the other member's private wallet must not count for $user.
        $privateWallet = Wallet::create([
            'household_id' => $household->id,
            'name' => 'Privát',
            'owner_id' => $other->id,
            'is_shared' => false,
        ]);
        $this->makeDebt($household, ['due_day' => 14], $privateWallet);

        $this->assertSame(1, $this->counts($user)['debts']);
        $this->assertSame(2, $this->counts($other->fresh())['debts']);
    }

    public function test_insurance_window_active_and_coverage_rules(): void
    {
        $household = $this->makeHousehold([
            'insurance_settings' => ['reminder_days_before' => 30],
        ]);
        $user = $this->makeUser($household);

        // Both dates in window: counts once.
        InsurancePolicy::create([
            'household_id' => $household->id, 'name' => 'A',
            'renewal_date' => '2026-12-20', 'covered_until' => '2026-12-25',
            'is_active' => true,
        ]);
        // Beyond window.
        InsurancePolicy::create([
            'household_id' => $household->id, 'name' => 'B',
            'renewal_date' => '2027-03-01', 'is_active' => true,
        ]);
        // Inactive.
        InsurancePolicy::create([
            'household_id' => $household->id, 'name' => 'C',
            'renewal_date' => '2026-12-20', 'is_active' => false,
        ]);
        // Coverage already ended: excluded even with a near renewal.
        InsurancePolicy::create([
            'household_id' => $household->id, 'name' => 'D',
            'renewal_date' => '2026-12-20', 'covered_until' => '2026-12-01',
            'is_active' => true,
        ]);

        $this->assertSame(1, $this->counts($user)['insurance']);

        // Shorter reminder window excludes the 20th (7 days away > 3).
        $household->update(['insurance_settings' => ['reminder_days_before' => 3]]);
        $this->assertSame(0, $this->counts($user->fresh())['insurance']);
    }
}
