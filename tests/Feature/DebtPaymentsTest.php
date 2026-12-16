<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * Common debt-payment record: instalments recorded from the budget page
 * and extra payments from the debts page share one endpoint/record, so
 * the same month's instalment cannot be recorded (and counted) twice.
 */
class DebtPaymentsTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private function actingUser(array $overrides = []): array
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household, $overrides);
        Sanctum::actingAs($user);

        return [$household, $user];
    }

    private function createDebt(array $overrides = []): array
    {
        $response = $this->postJson('/api/debts', array_merge([
            'name' => 'Teszt hitel',
            'targetAmount' => 1200000,
            'paidAmount' => 0,
            'annualInterestRate' => 12,
            'minimumPayment' => 50000,
            'status' => 'Van még',
        ], $overrides));
        $response->assertCreated();

        return $response->json();
    }

    private function paymentForPeriod(array $debt, string $period, string $kind): ?array
    {
        foreach ($debt['installmentPayments'] as $payment) {
            if ($payment['period'] === $period && $payment['kind'] === $kind) {
                return $payment;
            }
        }

        return null;
    }

    public function test_budget_installment_and_debt_extra_share_one_endpoint(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        // Budget page: regular instalment. Interest is estimated from the
        // remaining balance: 1 200 000 * 12 / 1200 = 12 000, so only the
        // 38 000 principal reduces the debt.
        $afterInstallment = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'paidAt' => '2026-12-03',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated()->json();

        $installment = $this->paymentForPeriod($afterInstallment, '2026-12', 'installment');
        $this->assertNotNull($installment);
        $this->assertNotEmpty($installment['id']);
        $this->assertSame(12000.0, (float) $installment['interestAmount']);
        $this->assertSame(38000.0, (float) $installment['principalAmount']);
        $this->assertSame(0.0, (float) $installment['feeAmount']);
        $this->assertSame(38000.0, (float) $afterInstallment['paidAmount']);
        $this->assertSame(['2026-12'], $afterInstallment['paidInstallmentMonths']);
        $this->assertSame('Van még', $afterInstallment['status']);

        // Debts page: extra payment in the same month is allowed and is
        // all principal by default.
        $afterExtra = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'paidAt' => '2026-12-20',
            'amount' => 100000,
            'source' => 'debt_pay',
            'kind' => 'extra',
        ])->assertCreated()->json();

        $extra = $this->paymentForPeriod($afterExtra, '2026-12', 'extra');
        $this->assertNotNull($extra);
        $this->assertSame(100000.0, (float) $extra['principalAmount']);
        $this->assertSame(138000.0, (float) $afterExtra['paidAmount']);
        $this->assertCount(2, $afterExtra['installmentPayments']);
    }

    public function test_second_installment_for_same_period_is_409_with_existing_payment(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        $first = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'paidAt' => '2026-12-03',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated()->json();
        $existingId = $first['installmentPayments'][0]['id'];

        // Same month again from the debts page: rejected, nothing changes.
        $conflict = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'paidAt' => '2026-12-05',
            'amount' => 50000,
            'source' => 'debt_pay',
            'kind' => 'installment',
        ]);
        $conflict->assertStatus(409);
        $this->assertSame($existingId, $conflict->json('existingPayment.id'));
        $this->assertNotEmpty($conflict->json('message'));

        // Omitting kind also counts as an instalment, so it cannot bypass.
        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'debt_pay',
        ])->assertStatus(409);

        $listed = $this->getJson('/api/debts')->assertOk()->json();
        $this->assertCount(1, $listed[0]['installmentPayments']);
        $this->assertSame(38000.0, (float) $listed[0]['paidAmount']);
    }

    public function test_explicit_extra_does_not_block_installment_or_mark_month_paid(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        $afterExtra = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 100000,
            'source' => 'debt_pay',
            'kind' => 'extra',
        ])->assertCreated()->json();
        $this->assertSame([], $afterExtra['paidInstallmentMonths']);

        $afterInstallment = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated()->json();
        $this->assertSame(['2026-12'], $afterInstallment['paidInstallmentMonths']);
    }

    public function test_patch_and_delete_adjust_paid_amount_by_principal_delta(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        $created = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'paidAt' => '2026-12-03',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated()->json();
        $installmentId = $created['installmentPayments'][0]['id'];

        $withExtra = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 10000,
            'source' => 'debt_pay',
            'kind' => 'extra',
        ])->assertCreated()->json();
        $this->assertSame(48000.0, (float) $withExtra['paidAmount']);

        // Patching the amount without a breakdown re-estimates interest
        // on the remaining balance before this payment (the 10 000 extra
        // already reduced it): 1 190 000 * 12 / 1200 = 11 900.
        $patched = $this->patchJson("/api/debts/{$debt['id']}/payments/{$installmentId}", [
            'amount' => 60000,
        ])->assertOk()->json();
        $installment = $this->paymentForPeriod($patched, '2026-12', 'installment');
        $this->assertSame(11900.0, (float) $installment['interestAmount']);
        $this->assertSame(48100.0, (float) $installment['principalAmount']);
        $this->assertSame(58100.0, (float) $patched['paidAmount']);

        // Deleting the instalment removes only its principal; the extra
        // payment stays and the month is no longer marked paid.
        $deleted = $this->deleteJson("/api/debts/{$debt['id']}/payments/{$installmentId}")
            ->assertOk()->json();
        $this->assertSame(10000.0, (float) $deleted['paidAmount']);
        $this->assertCount(1, $deleted['installmentPayments']);
        $this->assertSame('extra', $deleted['installmentPayments'][0]['kind']);
        $this->assertSame([], $deleted['paidInstallmentMonths']);

        // Unknown payment id is a 404, not a silent no-op.
        $this->deleteJson("/api/debts/{$debt['id']}/payments/{$installmentId}")
            ->assertNotFound();
    }

    public function test_patch_cannot_move_installment_into_occupied_period(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-11',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated();
        $december = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated()->json();
        $decemberId = $this->paymentForPeriod($december, '2026-12', 'installment')['id'];

        $this->patchJson("/api/debts/{$debt['id']}/payments/{$decemberId}", [
            'period' => '2026-11',
        ])->assertStatus(409);

        // Reclassifying an extra payment into an occupied month is also
        // rejected.
        $withExtra = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 10000,
            'source' => 'debt_pay',
            'kind' => 'extra',
        ])->assertCreated()->json();
        $extraId = $this->paymentForPeriod($withExtra, '2026-12', 'extra')['id'];
        $this->patchJson("/api/debts/{$debt['id']}/payments/{$extraId}", [
            'kind' => 'installment',
        ])->assertStatus(409);
    }

    public function test_supplied_breakdown_must_add_up_to_amount(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        $created = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
            'principalAmount' => 37000,
            'interestAmount' => 12000,
            'feeAmount' => 1000,
        ])->assertCreated()->json();
        $this->assertSame(37000.0, (float) $created['paidAmount']);
        $paymentId = $created['installmentPayments'][0]['id'];

        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2027-01',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
            'principalAmount' => 40000,
            'interestAmount' => 12000,
            'feeAmount' => 0,
        ])->assertUnprocessable();

        $this->patchJson("/api/debts/{$debt['id']}/payments/{$paymentId}", [
            'principalAmount' => 99999,
        ])->assertUnprocessable();
    }

    public function test_legacy_rows_are_normalised_with_stable_ids_and_unknown_kind(): void
    {
        $this->actingUser();
        // Pre-existing data in the old shape: no id/kind/breakdown, the
        // same month recorded from both pages (the suspected duplicate).
        $debt = $this->createDebt([
            'paidAmount' => 100000,
            'paidInstallmentMonths' => ['2026-12'],
            'installmentPayments' => [
                ['period' => '2026-12', 'paidAt' => '2026-12-03', 'amount' => 50000, 'source' => 'budget', 'note' => null],
                ['period' => '2026-12', 'paidAt' => '2026-12-04', 'amount' => 50000, 'source' => 'debt_pay', 'note' => null],
            ],
        ]);

        $listed = $this->getJson('/api/debts')->assertOk()->json()[0];
        $listedAgain = $this->getJson('/api/debts')->assertOk()->json()[0];
        $this->assertSame(
            array_column($listed['installmentPayments'], 'id'),
            array_column($listedAgain['installmentPayments'], 'id'),
            'legacy ids must be stable across reads',
        );

        $budget = collect($listed['installmentPayments'])->firstWhere('source', 'budget');
        $debtPay = collect($listed['installmentPayments'])->firstWhere('source', 'debt_pay');
        $this->assertSame('installment', $budget['kind']);
        $this->assertSame('extra', $debtPay['kind']);
        $this->assertFalse($debtPay['kindExplicit'], 'legacy debt_pay kind is unknown, only flagged');
        // Legacy rows counted in full towards paidAmount.
        $this->assertSame(50000.0, (float) $budget['principalAmount']);
        $this->assertSame(50000.0, (float) $debtPay['principalAmount']);

        // The suspected duplicate is not deleted, and a further
        // instalment for the month is rejected.
        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertStatus(409);

        // Resending the existing rows unchanged through the generic
        // update keeps both rows and their unclassified state.
        $resent = $this->patchJson("/api/debts/{$debt['id']}", [
            'installmentPayments' => $listed['installmentPayments'],
            'paidInstallmentMonths' => $listed['paidInstallmentMonths'],
        ])->assertOk()->json();
        $this->assertCount(2, $resent['installmentPayments']);
        $resentDebtPay = collect($resent['installmentPayments'])->firstWhere('source', 'debt_pay');
        $this->assertFalse($resentDebtPay['kindExplicit']);
        $this->assertSame($debtPay['id'], $resentDebtPay['id']);

        // Deleting one legacy row by its normalised id removes only it.
        $deleted = $this->deleteJson("/api/debts/{$debt['id']}/payments/{$debtPay['id']}")
            ->assertOk()->json();
        $this->assertCount(1, $deleted['installmentPayments']);
        $this->assertSame(50000.0, (float) $deleted['paidAmount']);
        $this->assertSame(['2026-12'], $deleted['paidInstallmentMonths']);
    }

    public function test_legacy_debt_pay_row_blocks_installment_until_classified(): void
    {
        $this->actingUser();
        $debt = $this->createDebt([
            'paidAmount' => 50000,
            'installmentPayments' => [
                ['period' => '2026-12', 'paidAt' => '2026-12-04', 'amount' => 50000, 'source' => 'debt_pay', 'note' => null],
            ],
        ]);
        $legacyId = $debt['installmentPayments'][0]['id'];

        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertStatus(409);

        // Explicitly classifying it as extra frees the instalment slot.
        $classified = $this->patchJson("/api/debts/{$debt['id']}/payments/{$legacyId}", [
            'kind' => 'extra',
        ])->assertOk()->json();
        $this->assertTrue($classified['installmentPayments'][0]['kindExplicit']);
        $this->assertSame([], $classified['paidInstallmentMonths']);

        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated();
    }

    public function test_generic_update_cannot_create_duplicate_explicit_installment(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();

        $this->patchJson("/api/debts/{$debt['id']}", [
            'installmentPayments' => [
                ['period' => '2026-12', 'paidAt' => '2026-12-03', 'amount' => 50000, 'source' => 'budget', 'kind' => 'installment'],
                ['period' => '2026-12', 'paidAt' => '2026-12-04', 'amount' => 50000, 'source' => 'debt_pay', 'kind' => 'installment'],
            ],
        ])->assertStatus(409);

        // One instalment plus an explicit extra in the same month is fine.
        $ok = $this->patchJson("/api/debts/{$debt['id']}", [
            'installmentPayments' => [
                ['period' => '2026-12', 'paidAt' => '2026-12-03', 'amount' => 50000, 'source' => 'budget', 'kind' => 'installment'],
                ['period' => '2026-12', 'paidAt' => '2026-12-20', 'amount' => 10000, 'source' => 'debt_pay', 'kind' => 'extra'],
            ],
        ])->assertOk()->json();
        $this->assertCount(2, $ok['installmentPayments']);
        $this->assertSame(['2026-12'], $ok['paidInstallmentMonths']);
    }

    public function test_status_is_derived_from_paid_and_target(): void
    {
        $this->actingUser();
        $debt = $this->createDebt(['targetAmount' => 100000, 'annualInterestRate' => null]);

        $paidOff = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 100000,
            'source' => 'debt_pay',
            'kind' => 'extra',
        ])->assertCreated()->json();
        $this->assertSame('Maradt', $paidOff['status']);

        $paymentId = $paidOff['installmentPayments'][0]['id'];
        $reopened = $this->deleteJson("/api/debts/{$debt['id']}/payments/{$paymentId}")
            ->assertOk()->json();
        $this->assertSame('Van még', $reopened['status']);
        $this->assertSame(0.0, (float) $reopened['paidAmount']);
    }

    public function test_dismissed_duplicate_warning_persists_without_changing_payments(): void
    {
        $this->actingUser();
        $debt = $this->createDebt([
            'paidAmount' => 100000,
            'installmentPayments' => [
                ['period' => '2026-12', 'paidAt' => '2026-12-03', 'amount' => 50000, 'source' => 'budget', 'note' => null],
                ['period' => '2026-12', 'paidAt' => '2026-12-04', 'amount' => 50000, 'source' => 'debt_pay', 'note' => null],
            ],
        ]);
        $key = 'installment-period:2026-12:'.implode(':', array_column($debt['installmentPayments'], 'id'));

        $dismissed = $this->postJson("/api/debts/{$debt['id']}/duplicate-warnings/dismiss", [
            'key' => $key,
        ])->assertOk()->json();
        $this->assertSame([$key], $dismissed['dismissedDuplicateWarnings']);
        $this->assertCount(2, $dismissed['installmentPayments']);
        $this->assertSame(100000.0, (float) $dismissed['paidAmount']);

        // Idempotent, and still there on a fresh list read.
        $this->postJson("/api/debts/{$debt['id']}/duplicate-warnings/dismiss", ['key' => $key])
            ->assertOk()->assertJsonPath('dismissedDuplicateWarnings', [$key]);
        $listed = $this->getJson('/api/debts')->assertOk()->json()[0];
        $this->assertSame([$key], $listed['dismissedDuplicateWarnings']);

        $this->postJson("/api/debts/{$debt['id']}/duplicate-warnings/dismiss", ['key' => 'anything'])
            ->assertUnprocessable();
    }

    public function test_other_household_cannot_touch_payments(): void
    {
        $this->actingUser();
        $debt = $this->createDebt();
        $created = $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2026-12',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertCreated()->json();
        $paymentId = $created['installmentPayments'][0]['id'];

        $otherHousehold = $this->makeHousehold();
        Sanctum::actingAs($this->makeUser($otherHousehold));

        $this->postJson("/api/debts/{$debt['id']}/payments", [
            'period' => '2027-01',
            'amount' => 50000,
            'source' => 'budget',
            'kind' => 'installment',
        ])->assertNotFound();
        $this->patchJson("/api/debts/{$debt['id']}/payments/{$paymentId}", [
            'amount' => 1,
        ])->assertNotFound();
        $this->deleteJson("/api/debts/{$debt['id']}/payments/{$paymentId}")
            ->assertNotFound();
    }

    public function test_reader_and_partial_members_cannot_record_payments(): void
    {
        [$household] = $this->actingUser();
        $debt = $this->createDebt();

        foreach (['reader', 'partial'] as $role) {
            Sanctum::actingAs($this->makeUser($household, ['role' => $role]));
            $this->postJson("/api/debts/{$debt['id']}/payments", [
                'period' => '2026-12',
                'amount' => 50000,
                'source' => 'budget',
                'kind' => 'installment',
            ])->assertForbidden();
        }
    }
}
