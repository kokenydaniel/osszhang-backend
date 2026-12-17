<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\User;
use App\Models\Utility;
use App\Support\UtilitySplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * Dynamic utility split: configurable partner share percent with a
 * per-bill snapshot, and the payer recorded as a person.
 */
class UtilityDynamicSplitTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    /** @return array{0: Household, 1: User, 2: User} household, admin, partner */
    private function householdWithSplit(int|float $partnerSharePercent = 70): array
    {
        $household = $this->makeHousehold();
        $admin = $this->makeUser($household, [
            'first_name' => 'Tulaj',
            'last_name' => 'Teszt',
            'role' => 'admin',
        ]);
        $partner = $this->makeUser($household, [
            'first_name' => 'Partner',
            'last_name' => 'Teszt',
            'role' => 'partial',
            'permissions' => ['utilities'],
        ]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utility_split_partner_id' => $partner->id,
            'utilities_settings' => ['partner_share_percent' => $partnerSharePercent],
        ])->assertOk()
            ->assertJsonPath('utilities_settings.partner_share_percent', $partnerSharePercent);

        return [$household->fresh(), $admin, $partner];
    }

    private function createBill(array $overrides = []): array
    {
        return $this->postJson('/api/utilities', array_merge([
            'type' => 'Áram',
            'total' => 10000,
            'dueDate' => '2026-11-15',
            'paidDate' => '2026-11-14',
            'splitRule' => 'shared',
        ], $overrides))->assertCreated()->json();
    }

    private function utilitySplit(): array
    {
        return $this->getJson('/api/settlements')->assertOk()->json('utility_split');
    }

    public function test_ratio_70_30_both_payer_directions(): void
    {
        [, $admin, $partner] = $this->householdWithSplit(70);

        // Household side paid: partner owes 70% of 10 000.
        $householdBill = $this->createBill(['paidByUserId' => $admin->id]);
        $this->assertSame('household', $householdBill['paidBy']);
        $this->assertSame($admin->id, $householdBill['paidByUserId']);
        $this->assertSame(70, $householdBill['partnerSharePercent']);

        // Partner paid: household owes the 30% remainder.
        $partnerBill = $this->createBill([
            'type' => 'Víz',
            'paidByUserId' => $partner->id,
        ]);
        $this->assertSame('partner', $partnerBill['paidBy']);
        $this->assertSame($partner->id, $partnerBill['paidByUserId']);

        $split = $this->utilitySplit();
        $this->assertSame(70, $split['partner_share_percent']);
        $this->assertSame($partner->id, $split['partner']['id']);
        $this->assertSame('Partner Teszt', $split['partner']['name']);
        $this->assertCount(1, $split['open_months']);
        $this->assertSame(7000.0, (float) $split['open_months'][0]['partner_owes']);
        $this->assertSame(3000.0, (float) $split['open_months'][0]['household_owes']);
        $this->assertSame(4000.0, (float) $split['total_net_amount']);
    }

    public function test_shares_round_and_sum_to_total(): void
    {
        // 33% of 10 001 = 3 300.33; the household remainder makes the
        // two shares sum back to the total.
        $this->assertSame(3300.33, UtilitySplit::partnerShare(10001, 33));
        $this->assertSame(6700.67, UtilitySplit::householdShare(10001, 33));
        $this->assertSame(
            10001.0,
            UtilitySplit::partnerShare(10001, 33) + UtilitySplit::householdShare(10001, 33),
        );
        $this->assertSame(50, UtilitySplit::normalizePartnerSharePercent(null));
        $this->assertSame(0, UtilitySplit::normalizePartnerSharePercent(-5));
        $this->assertSame(100, UtilitySplit::normalizePartnerSharePercent(140));
    }

    public function test_private_rules_stay_100_percent_with_ratio(): void
    {
        [, , $partner] = $this->householdWithSplit(70);

        // Household-private bill paid by the partner: full amount back,
        // the 70% ratio does not apply.
        $this->createBill([
            'total' => 5000,
            'paidByUserId' => $partner->id,
            'splitRule' => 'household-private',
        ]);

        $split = $this->utilitySplit();
        $this->assertSame(0.0, (float) $split['open_months'][0]['partner_owes']);
        $this->assertSame(5000.0, (float) $split['open_months'][0]['household_owes']);
    }

    public function test_legacy_bill_without_snapshot_counts_as_50(): void
    {
        [$household] = $this->householdWithSplit(70);

        // Column-only legacy bill: no encrypted payload, no snapshot.
        Utility::create([
            'household_id' => $household->id,
            'type' => 'Gáz',
            'total' => 8000,
            'due_date' => '2026-11-10',
            'paid_date' => '2026-11-09',
            'paid_by' => 'household',
            'split_rule' => 'shared',
        ]);

        $bills = collect($this->getJson('/api/utilities')->assertOk()->json('bills'));
        $legacy = $bills->firstWhere('type', 'Gáz');
        $this->assertSame(50, $legacy['partnerSharePercent']);
        $this->assertNull($legacy['paidByUserId']);

        $split = $this->utilitySplit();
        $this->assertSame(4000.0, (float) $split['open_months'][0]['partner_owes']);
    }

    public function test_snapshot_preserved_after_household_default_changes(): void
    {
        [, $admin] = $this->householdWithSplit(70);

        $bill = $this->createBill(['paidByUserId' => $admin->id]);
        $this->assertSame(70, $bill['partnerSharePercent']);

        // Changing the household default must not rewrite the bill.
        $this->putJson('/api/household', [
            'utilities_settings' => ['partner_share_percent' => 30],
        ])->assertOk()->assertJsonPath('utilities_settings.partner_share_percent', 30);

        $bills = collect($this->getJson('/api/utilities')->assertOk()->json('bills'));
        $this->assertSame(70, $bills->firstWhere('id', $bill['id'])['partnerSharePercent']);
        $split = $this->utilitySplit();
        $this->assertSame(30, $split['partner_share_percent']);
        $this->assertSame(7000.0, (float) $split['open_months'][0]['partner_owes']);

        // A new bill snapshots the new default; an explicit ratio wins.
        $newBill = $this->createBill(['type' => 'Víz', 'paidByUserId' => $admin->id]);
        $this->assertSame(30, $newBill['partnerSharePercent']);
        $explicit = $this->createBill([
            'type' => 'Internet',
            'paidByUserId' => $admin->id,
            'partnerSharePercent' => 25,
        ]);
        $this->assertSame(25, $explicit['partnerSharePercent']);

        // Updating the ratio on a bill changes its snapshot.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'partnerSharePercent' => 20,
        ])->assertOk()->json();
        $this->assertSame(20, $updated['partnerSharePercent']);
    }

    public function test_clone_uses_household_default_not_source_ratio(): void
    {
        [, $admin] = $this->householdWithSplit(70);

        $this->createBill([
            'paidByUserId' => $admin->id,
            'partnerSharePercent' => 30,
        ]);

        $response = $this->postJson('/api/utilities/clone', [
            'month' => 12,
            'year' => 2026,
        ])->assertOk()->json();

        $cloned = collect($response['bills'])
            ->first(fn ($b) => str_starts_with($b['dueDate'], '2026-12'));
        $this->assertNotNull($cloned);
        $this->assertSame(70, $cloned['partnerSharePercent']);
        $this->assertNull($cloned['paidBy']);
        $this->assertNull($cloned['paidByUserId']);
    }

    public function test_payer_person_derives_side_and_clearing_clears_both(): void
    {
        [, $admin, $partner] = $this->householdWithSplit(70);

        // The person wins over a contradicting submitted side.
        $bill = $this->createBill([
            'paidBy' => 'household',
            'paidByUserId' => $partner->id,
        ]);
        $this->assertSame('partner', $bill['paidBy']);
        $this->assertSame($partner->id, $bill['paidByUserId']);

        // Legacy side alone: no person stored.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'paidBy' => 'household',
        ])->assertOk()->json();
        $this->assertSame('household', $updated['paidBy']);
        $this->assertNull($updated['paidByUserId']);

        // Person again, then clearing the payer clears both.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'paidByUserId' => $admin->id,
        ])->assertOk()->json();
        $this->assertSame('household', $updated['paidBy']);
        $this->assertSame($admin->id, $updated['paidByUserId']);

        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'paidByUserId' => null,
            'paidBy' => null,
        ])->assertOk()->json();
        $this->assertNull($updated['paidBy']);
        $this->assertNull($updated['paidByUserId']);
    }

    public function test_payer_person_must_be_same_household_member(): void
    {
        [, $admin] = $this->householdWithSplit(70);
        $otherHousehold = $this->makeHousehold();
        $outsider = $this->makeUser($otherHousehold, ['role' => 'admin']);

        $this->postJson('/api/utilities', [
            'type' => 'Áram',
            'total' => 10000,
            'dueDate' => '2026-11-15',
            'paidByUserId' => $outsider->id,
            'splitRule' => 'shared',
        ])->assertStatus(422);

        $bill = $this->createBill(['paidByUserId' => $admin->id]);
        $this->putJson('/api/utilities/'.$bill['id'], [
            'paidByUserId' => $outsider->id,
        ])->assertStatus(422);

        // The bill is unchanged after the rejected update.
        $bills = collect($this->getJson('/api/utilities')->assertOk()->json('bills'));
        $this->assertSame($admin->id, $bills->firstWhere('id', $bill['id'])['paidByUserId']);
    }

    public function test_household_default_validation_and_enabling_requires_partner(): void
    {
        $household = $this->makeHousehold();
        $admin = $this->makeUser($household, ['role' => 'admin']);
        $member = $this->makeUser($household, ['role' => 'editor']);
        Sanctum::actingAs($admin);

        // Default ratio must be numeric within 0-100.
        foreach ([101, -1, 'sok'] as $invalid) {
            $this->putJson('/api/household', [
                'utilities_settings' => ['partner_share_percent' => $invalid],
            ])->assertStatus(422)
                ->assertJsonValidationErrors('utilities_settings.partner_share_percent');
        }

        // Enabling the split without a partner is rejected...
        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
        ])->assertStatus(422);

        // ...but any same-household member can be the partner.
        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utility_split_partner_id' => $member->id,
            'utilities_settings' => ['partner_share_percent' => 60],
        ])->assertOk()
            ->assertJsonPath('utility_split_partner_id', $member->id)
            ->assertJsonPath('utilities_settings.partner_share_percent', 60);

        // Default payer must be a same-household member when set.
        $otherHousehold = $this->makeHousehold();
        $outsider = $this->makeUser($otherHousehold, ['role' => 'admin']);
        $this->putJson('/api/household', [
            'utilities_settings' => ['default_payer_user_id' => $outsider->id],
        ])->assertStatus(422);

        $this->putJson('/api/household', [
            'utilities_settings' => ['default_payer_user_id' => $member->id],
        ])->assertOk()
            ->assertJsonPath('utilities_settings.default_payer_user_id', $member->id)
            // The partial settings update kept the stored ratio.
            ->assertJsonPath('utilities_settings.partner_share_percent', 60);

        $this->putJson('/api/household', [
            'utilities_settings' => ['default_payer_user_id' => null],
        ])->assertOk()
            ->assertJsonPath('utilities_settings.default_payer_user_id', null);
    }

    public function test_legacy_enabled_without_partner_allows_unrelated_updates(): void
    {
        $household = $this->makeHousehold([
            'utility_split_enabled' => true,
            'utility_split_partner_id' => null,
        ]);
        $admin = $this->makeUser($household, ['role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->putJson('/api/household', ['name' => 'Új név'])
            ->assertOk()
            ->assertJsonPath('name', 'Új név')
            ->assertJsonPath('utilities_settings.partner_share_percent', 50);
    }

    public function test_partial_member_payload_includes_ratio_and_partner(): void
    {
        [, $admin, $partner] = $this->householdWithSplit(70);
        $this->createBill(['paidByUserId' => $admin->id]);

        Sanctum::actingAs($partner);

        $payload = $this->getJson('/api/settlements')->assertOk()->json();
        $this->assertSame([], $payload['balances']);
        $this->assertSame([], $payload['history']);
        $this->assertTrue($payload['utility_split']['enabled']);
        $this->assertSame(70, $payload['utility_split']['partner_share_percent']);
        $this->assertSame($partner->id, $payload['utility_split']['partner']['id']);
        $this->assertSame('Partner Teszt', $payload['utility_split']['partner']['name']);
        $this->assertSame(7000.0, (float) $payload['utility_split']['total_net_amount']);
    }

    public function test_template_may_carry_ratio(): void
    {
        $this->householdWithSplit(70);

        $this->putJson('/api/household', [
            'utility_templates' => [
                ['type' => 'Internet', 'total' => 8990, 'due_day' => 5, 'split_rule' => 'shared', 'partner_share_percent' => 65],
                ['type' => 'Áram', 'total' => 18000, 'due_day' => 15, 'split_rule' => 'shared'],
            ],
        ])->assertOk()
            ->assertJsonPath('utility_templates.0.partner_share_percent', 65)
            ->assertJsonMissingPath('utility_templates.1.partner_share_percent');

        $this->putJson('/api/household', [
            'utility_templates' => [
                ['type' => 'Internet', 'total' => 8990, 'due_day' => 5, 'partner_share_percent' => 140],
            ],
        ])->assertStatus(422);
    }

    public function test_bill_ratio_validation(): void
    {
        [, $admin] = $this->householdWithSplit(70);

        $this->postJson('/api/utilities', [
            'type' => 'Áram',
            'total' => 10000,
            'dueDate' => '2026-11-15',
            'paidByUserId' => $admin->id,
            'partnerSharePercent' => 101,
        ])->assertStatus(422)->assertJsonValidationErrors('partnerSharePercent');

        $bill = $this->createBill(['paidByUserId' => $admin->id]);
        $this->putJson('/api/utilities/'.$bill['id'], [
            'partnerSharePercent' => -1,
        ])->assertStatus(422)->assertJsonValidationErrors('partnerSharePercent');
    }
}
