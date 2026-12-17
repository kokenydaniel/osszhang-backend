<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilitySettlement;
use App\Services\WalletProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * Multi-participant utility split: household default participants,
 * per-bill snapshots and overrides, participant balances/transfers,
 * private owners, multi settlement and legacy preservation.
 */
class UtilityMultiParticipantTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    /** @return array{0: Household, 1: User, 2: User, 3: User} household, Anna, Bence, Csilla */
    private function householdWithThreeMembers(): array
    {
        $household = $this->makeHousehold();
        $anna = $this->makeUser($household, [
            'first_name' => 'Anna', 'last_name' => 'Teszt', 'role' => 'admin',
        ]);
        $bence = $this->makeUser($household, [
            'first_name' => 'Bence', 'last_name' => 'Teszt', 'role' => 'editor',
        ]);
        $csilla = $this->makeUser($household, [
            'first_name' => 'Csilla', 'last_name' => 'Teszt', 'role' => 'editor',
        ]);
        Sanctum::actingAs($anna);

        return [$household, $anna, $bence, $csilla];
    }

    private function saveParticipants(User $anna, User $bence, User $csilla, array $percents = [50, 30, 20]): array
    {
        return $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utilities_settings' => [
                'split_participants' => [
                    ['user_id' => $anna->id, 'percent' => $percents[0]],
                    ['user_id' => $bence->id, 'percent' => $percents[1]],
                    ['user_id' => $csilla->id, 'percent' => $percents[2]],
                ],
            ],
        ])->assertOk()->json();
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

    private function balanceFor(array $month, int $userId): array
    {
        return collect($month['participant_balances'])->firstWhere('user_id', $userId);
    }

    public function test_settings_save_syncs_partner_and_percent(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();

        $response = $this->saveParticipants($anna, $bence, $csilla);

        // No partial participant and no chosen partner: the second
        // participant becomes the legacy partner, percent mirrored.
        $this->assertSame($bence->id, $response['utility_split_partner_id']);
        $this->assertSame(30, $response['utilities_settings']['partner_share_percent']);
        $this->assertSame([
            ['user_id' => $anna->id, 'percent' => 50],
            ['user_id' => $bence->id, 'percent' => 30],
            ['user_id' => $csilla->id, 'percent' => 20],
        ], $response['utilities_settings']['split_participants']);
        $this->assertTrue((bool) $household->fresh()->utility_split_enabled);
    }

    public function test_settings_validation_sum_unique_members_and_count(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $otherHousehold = $this->makeHousehold();
        $outsider = $this->makeUser($otherHousehold, ['role' => 'admin']);

        $invalidLists = [
            // Sum is not 100.
            [['user_id' => $anna->id, 'percent' => 50], ['user_id' => $bence->id, 'percent' => 30]],
            // Duplicate member.
            [['user_id' => $anna->id, 'percent' => 50], ['user_id' => $anna->id, 'percent' => 50]],
            // Not a household member.
            [['user_id' => $anna->id, 'percent' => 50], ['user_id' => $outsider->id, 'percent' => 50]],
            // Fewer than two participants.
            [['user_id' => $anna->id, 'percent' => 100]],
        ];

        foreach ($invalidLists as $list) {
            $this->putJson('/api/household', [
                'utilities_settings' => ['split_participants' => $list],
            ])->assertStatus(422)
                ->assertJsonValidationErrors('utilities_settings.split_participants');
        }

        // Nothing was stored by the rejected saves.
        $household = $this->getJson('/api/household')->assertOk()->json();
        $this->assertSame([], $household['utilities_settings']['split_participants']);
    }

    public function test_derived_default_from_legacy_partner_setup(): void
    {
        $household = $this->makeHousehold();
        $admin = $this->makeUser($household, [
            'first_name' => 'Anna', 'last_name' => 'Teszt', 'role' => 'admin',
        ]);
        $member = $this->makeUser($household, [
            'first_name' => 'Bence', 'last_name' => 'Teszt', 'role' => 'editor',
        ]);
        $partner = $this->makeUser($household, [
            'first_name' => 'Csilla', 'last_name' => 'Teszt',
            'role' => 'partial', 'permissions' => ['utilities'],
        ]);
        Sanctum::actingAs($admin);

        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utility_split_partner_id' => $partner->id,
            'utilities_settings' => ['partner_share_percent' => 70],
        ])->assertOk();

        // Derived two-person default: household side is the first
        // non-partner member with the remainder percent.
        $settings = $this->getJson('/api/household')->assertOk()
            ->json('utilities_settings');
        $this->assertSame([
            ['user_id' => $admin->id, 'percent' => 30],
            ['user_id' => $partner->id, 'percent' => 70],
        ], $settings['split_participants']);

        // The derived list is not frozen into storage: setting a
        // default payer changes the household-side person.
        $this->putJson('/api/household', [
            'utilities_settings' => ['default_payer_user_id' => $member->id],
        ])->assertOk();
        $settings = $this->getJson('/api/household')->assertOk()
            ->json('utilities_settings');
        $this->assertSame([
            ['user_id' => $member->id, 'percent' => 30],
            ['user_id' => $partner->id, 'percent' => 70],
        ], $settings['split_participants']);
        $this->assertSame(70, $settings['partner_share_percent']);
    }

    public function test_member_outside_participant_list_never_appears_in_balances(): void
    {
        // Settings participants: Anna + Csilla (partial partner) 50/50.
        // Bence is a full member outside the list: paying a bill or
        // owning a private cost must not add him to the settlement;
        // both count for Anna, the household-side participant, while
        // the breakdown still names him as the actual payer.
        $household = $this->makeHousehold();
        $anna = $this->makeUser($household, [
            'first_name' => 'Anna', 'last_name' => 'Teszt', 'role' => 'admin',
        ]);
        $bence = $this->makeUser($household, [
            'first_name' => 'Bence', 'last_name' => 'Teszt', 'role' => 'editor',
        ]);
        $csilla = $this->makeUser($household, [
            'first_name' => 'Csilla', 'last_name' => 'Teszt',
            'role' => 'partial', 'permissions' => ['utilities'],
        ]);
        Sanctum::actingAs($anna);

        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utilities_settings' => [
                'split_participants' => [
                    ['user_id' => $anna->id, 'percent' => 50],
                    ['user_id' => $csilla->id, 'percent' => 50],
                ],
            ],
        ])->assertOk();

        $this->createBill(['type' => 'Gáz', 'total' => 10000, 'paidByUserId' => $bence->id]);
        $this->createBill([
            'type' => 'Saját kuka', 'total' => 3267,
            'paidByUserId' => $anna->id, 'splitRule' => 'household-private',
            'privateOwnerUserId' => $bence->id,
        ]);
        $this->createBill(['type' => 'Biztosítás', 'total' => 6000, 'paidByUserId' => $csilla->id]);

        $split = $this->utilitySplit();
        $this->assertSame(
            [$anna->id, $csilla->id],
            array_column($split['participants'], 'user_id'),
        );

        $month = $split['open_months'][0];
        $this->assertSame(
            [$anna->id, $csilla->id],
            array_column($month['participant_balances'], 'user_id'),
        );
        $this->assertSame(2000.0, (float) $this->balanceFor($month, $anna->id)['balance']);
        $this->assertSame(-2000.0, (float) $this->balanceFor($month, $csilla->id)['balance']);

        $gas = collect($month['breakdown'])->firstWhere('name', 'Gáz');
        $this->assertSame($bence->id, $gas['paid_by_user_id']);
        $this->assertSame([$anna->id], $gas['credited_to_user_ids']);

        $private = collect($month['breakdown'])->firstWhere('name', 'Saját kuka');
        $this->assertSame(
            [['user_id' => $anna->id, 'name' => 'Anna Teszt', 'percent' => 100, 'amount' => 3267.0]],
            array_map(fn (array $s) => [
                'user_id' => $s['user_id'],
                'name' => $s['name'],
                'percent' => $s['percent'],
                'amount' => (float) $s['amount'],
            ], $private['shares']),
        );
    }

    public function test_bill_snapshot_override_balances_and_transfers(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveParticipants($anna, $bence, $csilla);

        // Default snapshot 50/30/20, paid by Anna.
        $bill = $this->createBill(['paidByUserId' => $anna->id]);
        $this->assertSame([
            ['userId' => $anna->id, 'percent' => 50],
            ['userId' => $bence->id, 'percent' => 30],
            ['userId' => $csilla->id, 'percent' => 20],
        ], $bill['splitParticipants']);
        $this->assertSame(30, $bill['partnerSharePercent']);
        $this->assertNull($bill['privateOwnerUserId']);

        // Per-bill override 40/40/20, paid by Bence.
        $override = $this->createBill([
            'type' => 'Víz',
            'paidByUserId' => $bence->id,
            'splitParticipants' => [
                ['userId' => $anna->id, 'percent' => 40],
                ['userId' => $bence->id, 'percent' => 40],
                ['userId' => $csilla->id, 'percent' => 20],
            ],
        ]);
        $this->assertSame(40, $override['partnerSharePercent']);

        $split = $this->utilitySplit();
        $this->assertSame([
            ['participant_id' => 'u'.$anna->id, 'user_id' => $anna->id, 'name' => 'Anna Teszt', 'is_group' => false, 'member_user_ids' => [$anna->id], 'percent' => 50],
            ['participant_id' => 'u'.$bence->id, 'user_id' => $bence->id, 'name' => 'Bence Teszt', 'is_group' => false, 'member_user_ids' => [$bence->id], 'percent' => 30],
            ['participant_id' => 'u'.$csilla->id, 'user_id' => $csilla->id, 'name' => 'Csilla Teszt', 'is_group' => false, 'member_user_ids' => [$csilla->id], 'percent' => 20],
        ], $split['participants']);
        $this->assertCount(1, $split['open_months']);
        $month = $split['open_months'][0];

        // Anna paid 10 000, bears 5 000 + 4 000; Bence paid 10 000,
        // bears 3 000 + 4 000; Csilla paid nothing, bears 2 000 + 2 000.
        $this->assertSame(1000.0, (float) $this->balanceFor($month, $anna->id)['balance']);
        $this->assertSame(3000.0, (float) $this->balanceFor($month, $bence->id)['balance']);
        $this->assertSame(-4000.0, (float) $this->balanceFor($month, $csilla->id)['balance']);
        $this->assertSame(9000.0, (float) $this->balanceFor($month, $anna->id)['share_total']);
        $this->assertSame(10000.0, (float) $this->balanceFor($month, $anna->id)['paid_total']);

        // Greedy minimal transfers: Csilla settles both creditors.
        $this->assertSame([
            [
                'from_participant_id' => 'u'.$csilla->id,
                'from_user_id' => $csilla->id, 'from_name' => 'Csilla Teszt',
                'to_participant_id' => 'u'.$bence->id,
                'to_user_id' => $bence->id, 'to_name' => 'Bence Teszt',
                'amount' => 3000.0,
            ],
            [
                'from_participant_id' => 'u'.$csilla->id,
                'from_user_id' => $csilla->id, 'from_name' => 'Csilla Teszt',
                'to_participant_id' => 'u'.$anna->id,
                'to_user_id' => $anna->id, 'to_name' => 'Anna Teszt',
                'amount' => 1000.0,
            ],
        ], array_map(fn (array $t) => [...$t, 'amount' => (float) $t['amount']], $month['transfers']));

        // Breakdown shares sum to each bill total.
        $this->assertCount(2, $month['breakdown']);
        foreach ($month['breakdown'] as $item) {
            $this->assertSame(
                (float) $item['total'],
                (float) collect($item['shares'])->sum('amount'),
            );
        }

        // Legacy gross figures stay partner-centric (partner = Bence):
        // his share of Anna's bill, and the others' shares of his bill.
        $this->assertSame(3000.0, (float) $month['partner_owes']);
        $this->assertSame(6000.0, (float) $month['household_owes']);
        $this->assertSame(-3000.0, (float) $month['net_amount']);
    }

    public function test_legacy_bills_keep_old_net(): void
    {
        $household = $this->makeHousehold();
        $admin = $this->makeUser($household, [
            'first_name' => 'Anna', 'last_name' => 'Teszt', 'role' => 'admin',
        ]);
        $partner = $this->makeUser($household, [
            'first_name' => 'Csilla', 'last_name' => 'Teszt',
            'role' => 'partial', 'permissions' => ['utilities'],
        ]);
        Sanctum::actingAs($admin);
        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utility_split_partner_id' => $partner->id,
        ])->assertOk();

        // Column-only legacy bills, no snapshot, no payer person.
        Utility::create([
            'household_id' => $household->id, 'type' => 'Gáz', 'total' => 8000,
            'due_date' => '2026-11-10', 'paid_date' => '2026-11-09',
            'paid_by' => 'household', 'split_rule' => 'shared',
        ]);
        Utility::create([
            'household_id' => $household->id, 'type' => 'Víz', 'total' => 6000,
            'due_date' => '2026-11-12', 'paid_date' => '2026-11-11',
            'paid_by' => 'partner', 'split_rule' => 'shared',
        ]);

        $split = $this->utilitySplit();
        $month = $split['open_months'][0];
        // Old two-side math at 50%: partner owes 4 000, household 3 000.
        $this->assertSame(4000.0, (float) $month['partner_owes']);
        $this->assertSame(3000.0, (float) $month['household_owes']);
        $this->assertSame(1000.0, (float) $split['total_net_amount']);
        $this->assertSame(-1000.0, (float) $this->balanceFor($month, $partner->id)['balance']);
        $this->assertSame(1000.0, (float) $this->balanceFor($month, $admin->id)['balance']);
        $this->assertSame($partner->id, $month['transfers'][0]['from_user_id']);
        $this->assertSame($admin->id, $month['transfers'][0]['to_user_id']);
        $this->assertSame(1000.0, (float) $month['transfers'][0]['amount']);
    }

    public function test_legacy_bill_in_multi_household_splits_remainder_proportionally(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveParticipants($anna, $bence, $csilla);

        // Legacy bill (no snapshot): partner Bence bears the stored
        // 50% default, Anna and Csilla share the remainder in
        // proportion to their 50:20 default percents.
        Utility::create([
            'household_id' => $household->id, 'type' => 'Gáz', 'total' => 10000,
            'due_date' => '2026-11-10', 'paid_date' => '2026-11-09',
            'paid_by' => 'household', 'split_rule' => 'shared',
        ]);

        $month = $this->utilitySplit()['open_months'][0];
        $shares = collect($month['breakdown'][0]['shares'])
            ->mapWithKeys(fn (array $s) => [$s['user_id'] => (float) $s['amount']]);
        $this->assertSame(5000.0, $shares[$bence->id]);
        $this->assertSame(3571.43, $shares[$anna->id]);
        $this->assertSame(1428.57, $shares[$csilla->id]);
        $this->assertSame(10000.0, (float) $shares->sum());
    }

    public function test_private_owner_bears_all_and_survives_edits(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveParticipants($anna, $bence, $csilla);

        $bill = $this->createBill([
            'total' => 6000,
            'paidByUserId' => $anna->id,
            'splitRule' => 'household-private',
            'privateOwnerUserId' => $csilla->id,
        ]);
        $this->assertSame($csilla->id, $bill['privateOwnerUserId']);

        $month = $this->utilitySplit()['open_months'][0];
        $this->assertSame(-6000.0, (float) $this->balanceFor($month, $csilla->id)['balance']);
        $this->assertSame(6000.0, (float) $this->balanceFor($month, $anna->id)['balance']);
        $this->assertSame(0.0, (float) $this->balanceFor($month, $bence->id)['balance']);

        // Editing another field keeps owner and participants.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], ['total' => 7000])
            ->assertOk()->json();
        $this->assertSame($csilla->id, $updated['privateOwnerUserId']);
        $this->assertCount(3, $updated['splitParticipants']);

        // Switching back to shared clears the private owner.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], ['splitRule' => 'shared'])
            ->assertOk()->json();
        $this->assertNull($updated['privateOwnerUserId']);

        // A private owner outside the household is rejected.
        $otherHousehold = $this->makeHousehold();
        $outsider = $this->makeUser($otherHousehold, ['role' => 'admin']);
        $this->postJson('/api/utilities', [
            'type' => 'Áram', 'total' => 1000, 'dueDate' => '2026-11-15',
            'privateOwnerUserId' => $outsider->id,
        ])->assertStatus(422);
    }

    public function test_bill_participants_validation_and_reset_to_default(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveParticipants($anna, $bence, $csilla);

        // Sum must be exactly 100 on bills too.
        $this->postJson('/api/utilities', [
            'type' => 'Áram', 'total' => 1000, 'dueDate' => '2026-11-15',
            'splitParticipants' => [
                ['userId' => $anna->id, 'percent' => 60],
                ['userId' => $bence->id, 'percent' => 30],
            ],
        ])->assertStatus(422);

        $bill = $this->createBill([
            'paidByUserId' => $anna->id,
            'splitParticipants' => [
                ['userId' => $anna->id, 'percent' => 100],
            ],
        ]);
        $this->assertSame([['userId' => $anna->id, 'percent' => 100]], $bill['splitParticipants']);

        // Explicit null resets to the household default participants.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'splitParticipants' => null,
        ])->assertOk()->json();
        $this->assertSame([
            ['userId' => $anna->id, 'percent' => 50],
            ['userId' => $bence->id, 'percent' => 30],
            ['userId' => $csilla->id, 'percent' => 20],
        ], $updated['splitParticipants']);
        $this->assertSame(30, $updated['partnerSharePercent']);
    }

    public function test_settle_multi_internal_transfers_and_unsettle(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveParticipants($anna, $bence, $csilla);
        $this->createBill(['paidByUserId' => $anna->id]);
        $this->createBill([
            'type' => 'Víz',
            'paidByUserId' => $bence->id,
            'splitParticipants' => [
                ['userId' => $anna->id, 'percent' => 40],
                ['userId' => $bence->id, 'percent' => 40],
                ['userId' => $csilla->id, 'percent' => 20],
            ],
        ]);

        $wallet = app(WalletProvisioningService::class)->ensureSharedWallet($household);
        $balanceBefore = (float) $wallet->manual_balance;

        $response = $this->postJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 11,
        ])->assertOk()->json();

        $settlement = $response['settlement'];
        $this->assertSame('multi', $settlement['direction']);
        $this->assertSame(4000.0, (float) $settlement['amount']);
        $this->assertCount(2, $settlement['transfers']);
        // All full members: internal transfers, no wallet transaction.
        $this->assertNull($settlement['transactionId']);
        $this->assertSame(0, Transaction::count());
        $this->assertSame($balanceBefore, (float) $wallet->fresh()->manual_balance);
        $this->assertSame([], $this->utilitySplit()['open_months']);

        $this->deleteJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 11,
        ])->assertOk();
        $this->assertSame(0, UtilitySettlement::count());
        $this->assertSame($balanceBefore, (float) $wallet->fresh()->manual_balance);
        $this->assertCount(1, $this->utilitySplit()['open_months']);
    }

    public function test_settle_partial_boundary_wallet_transaction_and_unsettle(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $csilla->update(['role' => 'partial', 'permissions' => ['utilities']]);
        $this->saveParticipants($anna, $bence, $csilla, [40, 30, 30]);

        // The partial participant is the legacy partner.
        $household->refresh();
        $this->assertSame($csilla->id, (int) $household->utility_split_partner_id);
        $this->assertSame(30, $household->utilityPartnerSharePercent());

        $this->createBill(['paidByUserId' => $anna->id]);

        // Partial viewer only sees their own position.
        Sanctum::actingAs($csilla->fresh());
        $split = $this->utilitySplit();
        $this->assertCount(1, $split['participants']);
        $this->assertSame($csilla->id, $split['participants'][0]['user_id']);
        $month = $split['open_months'][0];
        $this->assertCount(1, $month['participant_balances']);
        $this->assertSame(-3000.0, (float) $month['participant_balances'][0]['balance']);
        $this->assertCount(1, $month['transfers']);
        $this->assertSame($csilla->id, $month['transfers'][0]['from_user_id']);
        $this->assertCount(1, $month['breakdown'][0]['shares']);
        $this->assertSame($csilla->id, $month['breakdown'][0]['shares'][0]['user_id']);

        Sanctum::actingAs($anna);
        $wallet = app(WalletProvisioningService::class)->ensureSharedWallet($household);
        $balanceBefore = (float) $wallet->manual_balance;

        // Transfers: Bence -> Anna 3 000 (internal), Csilla -> Anna
        // 3 000 (crosses the partial boundary, wallet income).
        $response = $this->postJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 11,
        ])->assertOk()->json();
        $settlement = $response['settlement'];
        $this->assertSame('multi', $settlement['direction']);
        $this->assertSame(6000.0, (float) $settlement['amount']);
        $this->assertCount(2, $settlement['transfers']);
        $this->assertNotNull($settlement['transactionId']);
        $this->assertSame(1, Transaction::count());
        $this->assertSame($balanceBefore + 3000, (float) $wallet->fresh()->manual_balance);

        $this->deleteJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 11,
        ])->assertOk();
        $this->assertSame(0, UtilitySettlement::count());
        $this->assertSame(0, Transaction::count());
        $this->assertSame($balanceBefore, (float) $wallet->fresh()->manual_balance);
    }

    public function test_partial_member_joins_stored_participants(): void
    {
        [$household, $anna, $bence] = $this->householdWithThreeMembers();

        // Two-person stored list first (partner syncs to Bence, 40%).
        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utilities_settings' => [
                'split_participants' => [
                    ['user_id' => $anna->id, 'percent' => 60],
                    ['user_id' => $bence->id, 'percent' => 40],
                ],
            ],
        ])->assertOk();

        $response = $this->postJson('/api/household/members', [
            'first_name' => 'Csilla',
            'last_name' => 'Új',
            'username' => 'csilla_uj',
            'password' => 'hosszu-jelszo-123',
            'role' => 'partial',
            'permissions' => ['utilities'],
        ])->assertCreated();
        $partialId = $response->json('id');

        $household->refresh();
        $this->assertSame($partialId, (int) $household->utility_split_partner_id);

        // Appended with the partner percent (40), others scaled to 60.
        $participants = $household->utilitySplitParticipants();
        $this->assertSame([
            ['user_id' => $anna->id, 'percent' => 36],
            ['user_id' => $bence->id, 'percent' => 24],
            ['user_id' => $partialId, 'percent' => 40],
        ], $participants);
    }

    public function test_clone_snapshots_current_default_and_keeps_private_owner(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveParticipants($anna, $bence, $csilla);

        $this->createBill([
            'paidByUserId' => $anna->id,
            'splitRule' => 'household-private',
            'privateOwnerUserId' => $csilla->id,
            'splitParticipants' => [
                ['userId' => $anna->id, 'percent' => 100],
            ],
        ]);

        $response = $this->postJson('/api/utilities/clone', [
            'month' => 12, 'year' => 2026,
        ])->assertOk()->json();

        $cloned = collect($response['bills'])
            ->first(fn ($b) => str_starts_with($b['dueDate'], '2026-12'));
        $this->assertNotNull($cloned);
        $this->assertSame([
            ['userId' => $anna->id, 'percent' => 50],
            ['userId' => $bence->id, 'percent' => 30],
            ['userId' => $csilla->id, 'percent' => 20],
        ], $cloned['splitParticipants']);
        $this->assertSame($csilla->id, $cloned['privateOwnerUserId']);
        $this->assertSame(30, $cloned['partnerSharePercent']);
        $this->assertNull($cloned['paidByUserId']);
    }
}
