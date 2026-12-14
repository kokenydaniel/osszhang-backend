<?php

namespace Tests\Feature;

use App\Models\RentalExpense;
use App\Models\RentalIncomeEntry;
use App\Models\RentalProperty;
use App\Models\Saving;
use App\Models\Transaction;
use App\Models\UtilitySettlement;
use App\Models\Wallet;
use App\Services\BusinessOrderService;
use App\Services\Finance\TravelEligibleSavingsCalculator;
use App\Services\Finance\VatEstimationCalculator;
use App\Services\MeterService;
use App\Services\ReceivableService;
use App\Services\RentalService;
use App\Services\SavingService;
use App\Services\UtilityService;
use App\Services\WalletProvisioningService;
use App\Support\HufConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class FinanceFixesTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    // 3. Goal withdrawal: signed movements (was: abs() made -30k a deposit).
    public function test_goal_withdrawal_reduces_balance(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        $user = $this->makeUser($household);
        $savings = app(SavingService::class);

        $goal = $savings->create($user, [
            'institution' => 'Nyaralás cél',
            'type' => Saving::TYPE_GOAL,
            'goal_amount' => 200000,
            'current_amount' => 100000,
            'target_date' => now()->addYear()->toDateString(),
        ]);
        $this->assertSame(100000.0, (float) $goal['current_amount']);

        $after = $savings->addEntry($user, $goal['id'], [
            'amount' => -30000,
            'reason' => 'Kivét',
            'date' => now()->toDateString(),
        ]);
        $this->assertSame(70000.0, (float) $after['current_amount']);
        $this->assertSame(70000.0, (float) Saving::find($goal['id'])->current_amount);

        // Deleting the withdrawal restores the balance; deleting the last
        // remaining entry leaves 0, not a stale value.
        $withdrawal = collect($after['ledger'])->firstWhere('amount', -30000.0);
        $restored = $savings->deleteEntry($user, $goal['id'], $withdrawal['id']);
        $this->assertSame(100000.0, (float) $restored['current_amount']);

        $opening = collect($restored['ledger'])->first();
        $emptied = $savings->deleteEntry($user, $goal['id'], $opening['id']);
        $this->assertSame(0.0, (float) $emptied['current_amount']);
        $this->assertSame(0.0, (float) Saving::find($goal['id'])->current_amount);
    }

    // 3. Account balance single source: movements win over manual edits,
    // deleting the last movement zeroes the balance.
    public function test_account_balance_comes_from_movements(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        $user = $this->makeUser($household);
        $savings = app(SavingService::class);

        $account = $savings->create($user, [
            'institution' => 'Teszt bank',
            'type' => Saving::TYPE_ACCOUNT,
        ]);
        $withEntry = $savings->addEntry($user, $account['id'], [
            'amount' => 50000,
            'reason' => 'Befizetés',
            'date' => now()->toDateString(),
        ]);
        $this->assertSame(50000.0, (float) $withEntry['current_amount']);

        $manual = $savings->update($user, $account['id'], ['current_amount' => 999999]);
        $this->assertSame(50000.0, (float) $manual['current_amount']);

        $entry = collect($withEntry['ledger'])->first();
        $emptied = $savings->deleteEntry($user, $account['id'], $entry['id']);
        $this->assertSame(0.0, (float) $emptied['current_amount']);
        $this->assertSame(0.0, (float) Saving::find($account['id'])->current_amount);
    }

    // 4. Receivables: EUR converted to HUF, unknown currency excluded+flagged.
    public function test_receivable_totals_convert_to_huf(): void
    {
        $household = $this->makeHousehold(['receivables_enabled' => true]);
        $user = $this->makeUser($household);
        $service = app(ReceivableService::class);

        $contact = $service->createContact($user, ['name' => 'Teszt Elek']);
        foreach ([
            ['entryType' => 'lent', 'amount' => 100, 'currency' => 'EUR'],
            ['entryType' => 'lent', 'amount' => 10000, 'currency' => 'HUF'],
            ['entryType' => 'repaid', 'amount' => 10, 'currency' => 'EUR'],
            ['entryType' => 'lent', 'amount' => 100, 'currency' => 'XXX'],
        ] as $entry) {
            $service->createEntry($user, $contact['id'], $entry + [
                'source' => 'cash',
                'entryDate' => '2026-12-01',
            ]);
        }

        $index = $service->index($user);
        $row = $index['contacts'][0];
        // EUR rate from config: 395. 100 EUR + 10 000 HUF = 49 500 HUF.
        $this->assertSame(49500.0, (float) $row['totalLent']);
        $this->assertSame(3950.0, (float) $row['totalRepaid']);
        $this->assertSame(45550.0, (float) $row['outstanding']);
        $this->assertSame(['XXX'], $row['unconvertedCurrencies']);
        $this->assertFalse($row['isSettled']);
        $this->assertSame(45550.0, (float) $index['summary']['totalOutstanding']);
        $this->assertSame(['XXX'], $index['summary']['unconvertedCurrencies']);
    }

    public function test_huf_converter_unknown_currency_is_null_not_one_to_one(): void
    {
        $converter = new HufConverter;
        $this->assertSame(39500.0, $converter->toHuf(100, 'EUR'));
        $this->assertNull($converter->toHuf(100, 'XXX'));
        $this->assertNull($converter->convert(100, 'XXX', 'HUF'));
        $this->assertSame(100.0, $converter->convert(100, 'XXX', 'XXX'));
    }

    // 4. Rental summary converts to HUF.
    public function test_rental_summary_converts_to_huf(): void
    {
        $household = $this->makeHousehold(['rental_enabled' => true]);
        $user = $this->makeUser($household);

        $property = RentalProperty::create([
            'household_id' => $household->id,
            'name' => 'Lakás',
            'monthly_rent' => 100,
            'monthly_common_cost' => 0,
            'currency' => 'EUR',
            'is_active' => true,
        ]);
        RentalIncomeEntry::create([
            'rental_property_id' => $property->id,
            'amount' => 100,
            'currency' => 'EUR',
            'period_year' => 2026,
            'period_month' => 12,
            'due_date' => '2026-12-05',
            'paid_date' => '2026-12-05',
        ]);
        RentalExpense::create([
            'rental_property_id' => $property->id,
            'expense_type' => 'Javítás',
            'amount' => 5000,
            'currency' => 'HUF',
            'expense_date' => '2026-12-10',
        ]);

        $summary = app(RentalService::class)->index($user, 2026, 12)['summary'];
        $this->assertSame(39500.0, (float) $summary['expectedRent']);
        $this->assertSame(39500.0, (float) $summary['received']);
        $this->assertSame(5000.0, (float) $summary['ownerExpenses']);
        $this->assertSame(0.0, (float) $summary['outstanding']);
        $this->assertSame([], $summary['unconvertedCurrencies']);
    }

    // 5. VAT: encrypted orders count (was always 0), VAT deducted once.
    public function test_vat_estimation_counts_encrypted_orders_once(): void
    {
        $household = $this->makeHousehold([
            'business_enabled' => true,
            'business_settings' => [
                'tax_regime' => 'vat',
                'price_input_mode' => 'gross',
                'default_vat_percent' => 27,
                'revenue_basis' => 'documented_only',
            ],
        ]);
        $this->makeUser($household);

        app(BusinessOrderService::class)->create($household, [
            'customerName' => 'Vevő',
            'amount' => 127000,
            'date' => '2026-12-05',
            'invoiceId' => 'INV-2026-1',
            'hasInvoice' => true,
        ]);

        $result = app(VatEstimationCalculator::class)->calculate($household, 2026, 12);
        $this->assertSame(1, $result['order_count']);
        $this->assertSame(127000.0, (float) $result['gross_total']);
        $this->assertSame(100000.0, (float) $result['net_total']);
        $this->assertSame(27000.0, (float) $result['vat_amount']);
    }

    public function test_aam_vat_is_zero_and_revenue_counts(): void
    {
        $household = $this->makeHousehold([
            'business_enabled' => true,
            'business_settings' => [
                'tax_regime' => 'aam',
                'price_input_mode' => 'gross',
                'default_vat_percent' => 27,
                'revenue_basis' => 'all_orders',
                'income_tax_method' => 'cost_ratio',
                'cost_ratio_percent' => 40,
            ],
        ]);
        $this->makeUser($household);

        app(BusinessOrderService::class)->create($household, [
            'customerName' => 'Vevő',
            'amount' => 100000,
            'date' => '2026-12-05',
        ]);

        $result = app(VatEstimationCalculator::class)->calculate($household, 2026, 12);
        $this->assertSame(1, $result['order_count']);
        $this->assertSame(100000.0, (float) $result['net_total']);
        $this->assertSame(0.0, (float) $result['vat_amount']);
        $this->assertSame(60000.0, (float) $result['estimated_taxable_income']);
    }

    // 6. Travel: goal earmark is not added on top of account balance.
    public function test_travel_eligible_does_not_double_count_goal(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        $user = $this->makeUser($household);
        $savings = app(SavingService::class);

        $account = $savings->create($user, [
            'institution' => 'Bankszámla',
            'type' => Saving::TYPE_ACCOUNT,
        ]);
        $savings->addEntry($user, $account['id'], [
            'amount' => 100000, 'reason' => 'Egyenleg', 'date' => now()->toDateString(),
        ]);
        $savings->create($user, [
            'institution' => 'Nyaralás cél',
            'type' => Saving::TYPE_GOAL,
            'goal_amount' => 200000,
            'current_amount' => 40000,
            'target_date' => now()->addYear()->toDateString(),
        ]);

        $wallet = app(WalletProvisioningService::class)->ensureSharedWallet($household);
        $result = app(TravelEligibleSavingsCalculator::class)->compute($user, $wallet, $household);

        $this->assertSame(100000.0, (float) $result['total_huf']);
        $this->assertSame(100000.0, (float) $result['count_in_savings_total_huf']);
        $this->assertSame('goal_earmark', $result['excluded_items'][0]['reason'] ?? null);
    }

    // 8. Amount validation: negative/zero where a magnitude is required,
    // zero forbidden for signed movements, negative withdrawal allowed.
    public function test_amount_validation(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        $user = $this->makeUser($household);
        Sanctum::actingAs($user);

        $this->postJson('/api/transactions', [
            'type' => 'expense', 'description' => 'Teszt', 'category' => 'Egyéb',
            'amount' => -5000, 'dueDate' => '2026-12-10',
        ])->assertStatus(422);

        $this->postJson('/api/transactions', [
            'type' => 'expense', 'description' => 'Teszt', 'category' => 'Egyéb',
            'amount' => 0, 'dueDate' => '2026-12-10',
        ])->assertStatus(422);

        $goal = app(SavingService::class)->create($user, [
            'institution' => 'Cél',
            'type' => Saving::TYPE_GOAL,
            'goal_amount' => 100000,
            'current_amount' => 50000,
            'target_date' => now()->addYear()->toDateString(),
        ]);

        $this->postJson("/api/savings/{$goal['id']}/entries", [
            'amount' => 0, 'reason' => 'Nulla', 'date' => now()->toDateString(),
        ])->assertStatus(422);

        $this->postJson("/api/savings/{$goal['id']}/entries", [
            'amount' => -10000, 'reason' => 'Kivét', 'date' => now()->toDateString(),
        ])->assertOk()->assertJsonPath('current_amount', 40000);
    }

    // 12. Utility settlement double-submit: second call changes nothing.
    public function test_utility_settlement_is_idempotent(): void
    {
        $household = $this->makeHousehold([
            'utility_split_enabled' => true,
            'utilities_enabled' => true,
        ]);
        $user = $this->makeUser($household);
        $partner = $this->makeUser($household);
        $household->update(['utility_split_partner_id' => $partner->id]);
        $household->refresh();

        $utilities = app(UtilityService::class);
        $utilities->create($household, [
            'type' => 'Villany',
            'total' => 20000,
            'dueDate' => '2026-11-10',
            'paidDate' => '2026-11-10',
            'paidBy' => 'Mi',
            'splitRule' => 'shared',
        ]);

        $wallet = app(WalletProvisioningService::class)->ensureSharedWallet($household);
        $balanceBefore = (float) $wallet->manual_balance;

        $utilities->settleMonth($household, $user, ['year' => 2026, 'month' => 11]);

        $this->assertSame(1, UtilitySettlement::count());
        $this->assertSame(1, Transaction::count());
        $this->assertSame($balanceBefore + 10000, (float) Wallet::find($wallet->id)->manual_balance);

        try {
            $utilities->settleMonth($household, $user, ['year' => 2026, 'month' => 11]);
            $this->fail('Second settlement should be rejected.');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame(1, UtilitySettlement::count());
        $this->assertSame(1, Transaction::count());
        $this->assertSame($balanceBefore + 10000, (float) Wallet::find($wallet->id)->manual_balance);
    }

    // Phase 2: no user-visible "ledger" in help knowledge, ids preserved;
    // default meter icon is not an emoji.
    public function test_help_knowledge_and_meter_icon(): void
    {
        $data = json_decode(file_get_contents(config_path('help_knowledge.json')), true);
        $ids = [];
        foreach ($data['chunks'] as $chunk) {
            $ids[] = $chunk['id'];
            $this->assertStringNotContainsStringIgnoringCase('ledger', (string) ($chunk['title'] ?? ''));
            $this->assertStringNotContainsStringIgnoringCase('ledger', (string) ($chunk['body'] ?? ''));
        }
        $this->assertContains('budget.ledgerAmount', $ids);
        $this->assertContains('budget.yearLedger', $ids);

        $household = $this->makeHousehold();
        $meter = app(MeterService::class)->create($household, [
            'name' => 'Villanyóra',
            'unit' => 'kWh',
        ]);
        $this->assertSame('gauge', $meter['icon']);
    }
}
