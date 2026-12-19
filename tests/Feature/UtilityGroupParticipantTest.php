<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilitySettlement;
use App\Support\UtilitySplitParticipants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * Group utility-split participants: a group of members settles as one
 * participant (person entries and group entries side by side), payer
 * mapping into the group, private group/person bearers, validation,
 * legacy bills and member removal from a group.
 */
class UtilityGroupParticipantTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private const GROUP_ID = 'gkozos123';

    /** @return array{0: Household, 1: User, 2: User, 3: User} household, Anna, Bence, Csilla */
    private function householdWithThreeMembers(string $csillaRole = 'editor'): array
    {
        $household = $this->makeHousehold();
        $anna = $this->makeUser($household, [
            'first_name' => 'Anna', 'last_name' => 'Teszt', 'role' => 'admin',
        ]);
        $bence = $this->makeUser($household, [
            'first_name' => 'Bence', 'last_name' => 'Teszt', 'role' => 'editor',
        ]);
        $csilla = $this->makeUser($household, [
            'first_name' => 'Csilla', 'last_name' => 'Teszt', 'role' => $csillaRole,
            'permissions' => $csillaRole === 'partial' ? ['utilities'] : ['budget', 'utilities'],
        ]);
        Sanctum::actingAs($anna);

        return [$household, $anna, $bence, $csilla];
    }

    /** Group (Anna + Bence) 50% / Csilla 50%, as in the approved preview. */
    private function saveGroupParticipants(User $anna, User $bence, User $csilla): array
    {
        return $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utilities_settings' => [
                'split_participants' => [
                    [
                        'id' => self::GROUP_ID,
                        'name' => 'Közös kassza',
                        'member_user_ids' => [$anna->id, $bence->id],
                        'percent' => 50,
                    ],
                    ['user_id' => $csilla->id, 'percent' => 50],
                ],
            ],
        ])->assertOk()->json();
    }

    private function groupSnapshot(User $anna, User $bence, int $percent = 50): array
    {
        return [
            'id' => self::GROUP_ID,
            'name' => 'Közös kassza',
            'memberUserIds' => [$anna->id, $bence->id],
            'percent' => $percent,
        ];
    }

    private function createBill(array $overrides = []): array
    {
        return $this->postJson('/api/utilities', array_merge([
            'type' => 'Áram',
            'total' => 10000,
            'dueDate' => '2026-12-15',
            'paidDate' => '2026-12-14',
            'splitRule' => 'shared',
        ], $overrides))->assertCreated()->json();
    }

    private function utilitySplit(): array
    {
        return $this->getJson('/api/settlements')->assertOk()->json('utility_split');
    }

    private function balanceForParticipant(array $month, string $participantId): array
    {
        return collect($month['participant_balances'])->firstWhere('participant_id', $participantId);
    }

    public function test_settings_save_group_and_syncs_standalone_partner(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();

        $response = $this->saveGroupParticipants($anna, $bence, $csilla);

        // The only standalone person becomes the legacy partner.
        $this->assertSame($csilla->id, $response['utility_split_partner_id']);
        $this->assertSame(50, $response['utilities_settings']['partner_share_percent']);
        $this->assertSame([
            [
                'id' => self::GROUP_ID,
                'name' => 'Közös kassza',
                'member_user_ids' => [$anna->id, $bence->id],
                'percent' => 50,
            ],
            ['user_id' => $csilla->id, 'percent' => 50],
        ], $response['utilities_settings']['split_participants']);

        $split = $this->utilitySplit();
        $this->assertSame([
            [
                'participant_id' => self::GROUP_ID,
                'user_id' => null,
                'name' => 'Közös kassza',
                'is_group' => true,
                'member_user_ids' => [$anna->id, $bence->id],
                'percent' => 50,
            ],
            [
                'participant_id' => 'u'.$csilla->id,
                'user_id' => $csilla->id,
                'name' => 'Csilla Teszt',
                'is_group' => false,
                'member_user_ids' => [$csilla->id],
                'percent' => 50,
            ],
        ], $split['participants']);
    }

    public function test_preview_example_group_settles_as_one_participant(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // The approved preview's month, exactly.
        $gas = $this->createBill(['type' => 'Gáz', 'total' => 24000, 'paidByUserId' => $anna->id]);
        $this->assertSame([
            $this->groupSnapshot($anna, $bence),
            ['userId' => $csilla->id, 'percent' => 50],
        ], $gas['splitParticipants']);
        $this->createBill(['type' => 'Villany', 'total' => 16000, 'paidByUserId' => $csilla->id]);
        $this->createBill(['type' => 'Víz', 'total' => 10000, 'paidByUserId' => $bence->id]);
        $this->createBill([
            'type' => 'Internet', 'total' => 6000, 'paidByUserId' => $anna->id,
            'splitParticipants' => [
                $this->groupSnapshot($anna, $bence, 70),
                ['userId' => $csilla->id, 'percent' => 30],
            ],
        ]);
        $parking = $this->createBill([
            'type' => 'Parkolóbérlet', 'total' => 9000, 'paidByUserId' => $csilla->id,
            'splitRule' => 'household-private',
            'privateOwnerParticipant' => [
                'id' => self::GROUP_ID,
                'name' => 'Közös kassza',
                'memberUserIds' => [$anna->id, $bence->id],
            ],
        ]);
        $this->assertSame([
            'id' => self::GROUP_ID,
            'name' => 'Közös kassza',
            'memberUserIds' => [$anna->id, $bence->id],
        ], $parking['privateOwnerParticipant']);
        $this->assertNull($parking['privateOwnerUserId']);
        $this->createBill([
            'type' => 'Kuka', 'total' => 3000, 'paidByUserId' => $bence->id,
            'splitRule' => 'household-private',
            'privateOwnerUserId' => $csilla->id,
        ]);

        $month = $this->utilitySplit()['open_months'][0];

        // Group paid 43 000, bears 38 200; Csilla paid 25 000, bears
        // 29 800. No Anna–Bence balance exists inside the group.
        $group = $this->balanceForParticipant($month, self::GROUP_ID);
        $this->assertNull($group['user_id']);
        $this->assertSame('Közös kassza', $group['name']);
        $this->assertTrue($group['is_group']);
        $this->assertSame([$anna->id, $bence->id], $group['member_user_ids']);
        $this->assertSame(38200.0, (float) $group['share_total']);
        $this->assertSame(43000.0, (float) $group['paid_total']);
        $this->assertSame(4800.0, (float) $group['balance']);
        $this->assertSame(-4800.0, (float) $this->balanceForParticipant($month, 'u'.$csilla->id)['balance']);
        $this->assertCount(2, $month['participant_balances']);

        $this->assertSame([[
            'from_participant_id' => 'u'.$csilla->id,
            'from_user_id' => $csilla->id,
            'from_name' => 'Csilla Teszt',
            'to_participant_id' => self::GROUP_ID,
            'to_user_id' => null,
            'to_name' => 'Közös kassza',
            'amount' => 4800.0,
        ]], array_map(fn (array $t) => [...$t, 'amount' => (float) $t['amount']], $month['transfers']));

        // Both group members' payments credit the group; the breakdown
        // still names the actual payer person.
        $breakdown = collect($month['breakdown'])->keyBy('name');
        $this->assertSame('Anna Teszt', $breakdown['Gáz']['paid_by_name']);
        $this->assertSame([self::GROUP_ID], $breakdown['Gáz']['credited_to_participant_ids']);
        $this->assertSame([], $breakdown['Gáz']['credited_to_user_ids']);
        $this->assertSame('Bence Teszt', $breakdown['Víz']['paid_by_name']);
        $this->assertSame([self::GROUP_ID], $breakdown['Víz']['credited_to_participant_ids']);
        $this->assertSame(['u'.$csilla->id], $breakdown['Villany']['credited_to_participant_ids']);

        $gasGroupShare = collect($breakdown['Gáz']['shares'])
            ->firstWhere('participant_id', self::GROUP_ID);
        $this->assertNull($gasGroupShare['user_id']);
        $this->assertSame('Közös kassza', $gasGroupShare['name']);
        $this->assertTrue($gasGroupShare['is_group']);
        $this->assertSame([$anna->id, $bence->id], $gasGroupShare['member_user_ids']);
        $this->assertSame(12000.0, (float) $gasGroupShare['amount']);

        // Private group cost: the group bears all 9 000.
        $parkingShares = collect($breakdown['Parkolóbérlet']['shares']);
        $this->assertCount(1, $parkingShares);
        $this->assertSame(self::GROUP_ID, $parkingShares[0]['participant_id']);
        $this->assertSame(9000.0, (float) $parkingShares[0]['amount']);
    }

    public function test_private_person_in_group_is_borne_by_group(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // Anna's private cost, paid by Csilla: the group bears it.
        $this->createBill([
            'type' => 'Saját', 'total' => 4000, 'paidByUserId' => $csilla->id,
            'splitRule' => 'household-private',
            'privateOwnerUserId' => $anna->id,
        ]);

        $month = $this->utilitySplit()['open_months'][0];
        $this->assertSame(-4000.0, (float) $this->balanceForParticipant($month, self::GROUP_ID)['balance']);
        $this->assertSame(4000.0, (float) $this->balanceForParticipant($month, 'u'.$csilla->id)['balance']);
        $share = $month['breakdown'][0]['shares'][0];
        $this->assertSame(self::GROUP_ID, $share['participant_id']);
        $this->assertSame(100, $share['percent']);
    }

    public function test_private_group_bearer_update_and_clearing(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);
        $bill = $this->createBill(['paidByUserId' => $anna->id]);
        $this->assertNull($bill['privateOwnerParticipant']);

        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'splitRule' => 'household-private',
            'privateOwnerParticipant' => [
                'id' => self::GROUP_ID,
                'name' => 'Közös kassza',
                'memberUserIds' => [$anna->id, $bence->id],
            ],
        ])->assertOk()->json();
        $this->assertSame(self::GROUP_ID, $updated['privateOwnerParticipant']['id']);
        $this->assertNull($updated['privateOwnerUserId']);

        // A person bearer replaces the group bearer.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'privateOwnerUserId' => $csilla->id,
        ])->assertOk()->json();
        $this->assertSame($csilla->id, $updated['privateOwnerUserId']);
        $this->assertNull($updated['privateOwnerParticipant']);

        // Switching back to shared clears both bearers.
        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'splitRule' => 'shared',
        ])->assertOk()->json();
        $this->assertNull($updated['privateOwnerUserId']);
        $this->assertNull($updated['privateOwnerParticipant']);

        // Invalid group bearers are rejected with a Hungarian message.
        $this->postJson('/api/utilities', [
            'type' => 'Áram', 'total' => 1000, 'dueDate' => '2026-12-15',
            'privateOwnerParticipant' => [
                'id' => 'g1', 'name' => '', 'memberUserIds' => [$anna->id, $bence->id],
            ],
        ])->assertStatus(422);
        $this->postJson('/api/utilities', [
            'type' => 'Áram', 'total' => 1000, 'dueDate' => '2026-12-15',
            'privateOwnerParticipant' => [
                'id' => 'g1', 'name' => 'Csoport', 'memberUserIds' => [$anna->id],
            ],
        ])->assertStatus(422);
    }

    public function test_legacy_bill_with_group_defaults_keeps_two_side_math(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // Column-only legacy bills, no snapshot, no payer person.
        Utility::create([
            'household_id' => $household->id, 'type' => 'Gáz', 'total' => 10000,
            'due_date' => '2026-12-10', 'paid_date' => '2026-12-09',
            'paid_by' => 'household', 'split_rule' => 'shared',
        ]);
        Utility::create([
            'household_id' => $household->id, 'type' => 'Víz', 'total' => 6000,
            'due_date' => '2026-12-12', 'paid_date' => '2026-12-11',
            'paid_by' => 'partner', 'split_rule' => 'shared',
        ]);

        $split = $this->utilitySplit();
        $month = $split['open_months'][0];
        // Partner Csilla bears 50%, the group bears the remainder.
        $this->assertSame(5000.0, (float) $month['partner_owes']);
        $this->assertSame(3000.0, (float) $month['household_owes']);
        $this->assertSame(2000.0, (float) $split['total_net_amount']);
        $this->assertSame(2000.0, (float) $this->balanceForParticipant($month, self::GROUP_ID)['balance']);
        $this->assertSame(-2000.0, (float) $this->balanceForParticipant($month, 'u'.$csilla->id)['balance']);
        $this->assertSame(self::GROUP_ID, $month['transfers'][0]['to_participant_id']);
        $this->assertSame(2000.0, (float) $month['transfers'][0]['amount']);

        $gas = collect($month['breakdown'])->firstWhere('name', 'Gáz');
        $this->assertSame('Közös kassza', $gas['paid_by_name']);
        $this->assertNull($gas['paid_by_user_id']);
        $this->assertSame([self::GROUP_ID], $gas['credited_to_participant_ids']);
    }

    public function test_group_validation_overlap_partial_sum_and_shape(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $otherHousehold = $this->makeHousehold();
        $outsider = $this->makeUser($otherHousehold, ['role' => 'admin']);

        $group = fn (array $members, int $percent = 50, string $name = 'Közös kassza', string $id = self::GROUP_ID) => [
            'id' => $id, 'name' => $name, 'member_user_ids' => $members, 'percent' => $percent,
        ];

        $invalidLists = [
            // Member overlap: Anna in the group and standalone.
            [$group([$anna->id, $bence->id]), ['user_id' => $anna->id, 'percent' => 50]],
            // Member overlap across two groups.
            [$group([$anna->id, $bence->id]), $group([$bence->id, $csilla->id], 50, 'Másik', 'gmasik')],
            // Sum is not 100.
            [$group([$anna->id, $bence->id], 60), ['user_id' => $csilla->id, 'percent' => 30]],
            // Group with a single member.
            [$group([$anna->id]), ['user_id' => $csilla->id, 'percent' => 50]],
            // Empty and over-long group names.
            [$group([$anna->id, $bence->id], 50, ''), ['user_id' => $csilla->id, 'percent' => 50]],
            [$group([$anna->id, $bence->id], 50, str_repeat('a', 61)), ['user_id' => $csilla->id, 'percent' => 50]],
            // Outsider group member.
            [$group([$anna->id, $outsider->id]), ['user_id' => $csilla->id, 'percent' => 50]],
            // Duplicate group id.
            [$group([$anna->id, $bence->id]), $group([$csilla->id, $anna->id])],
        ];

        foreach ($invalidLists as $list) {
            $this->putJson('/api/household', [
                'utilities_settings' => ['split_participants' => $list],
            ])->assertStatus(422)
                ->assertJsonValidationErrors('utilities_settings.split_participants');
        }

        // A partial member cannot be a group member, in settings or
        // on a bill snapshot.
        $csilla->update(['role' => 'partial', 'permissions' => ['utilities']]);
        $this->putJson('/api/household', [
            'utilities_settings' => ['split_participants' => [
                $group([$anna->id, $csilla->id]),
                ['user_id' => $bence->id, 'percent' => 50],
            ]],
        ])->assertStatus(422)
            ->assertJsonValidationErrors('utilities_settings.split_participants');

        $this->saveGroupParticipants($anna, $bence, $csilla);
        $this->postJson('/api/utilities', [
            'type' => 'Áram', 'total' => 1000, 'dueDate' => '2026-12-15',
            'splitParticipants' => [
                ['id' => 'g1', 'name' => 'Csoport', 'memberUserIds' => [$anna->id, $csilla->id], 'percent' => 50],
                ['userId' => $bence->id, 'percent' => 50],
            ],
        ])->assertStatus(422);

        // Overlap on a bill snapshot is rejected too.
        $this->postJson('/api/utilities', [
            'type' => 'Áram', 'total' => 1000, 'dueDate' => '2026-12-15',
            'splitParticipants' => [
                $this->groupSnapshot($anna, $bence),
                ['userId' => $anna->id, 'percent' => 50],
            ],
        ])->assertStatus(422);
    }

    public function test_partial_viewer_sees_only_own_position_with_group(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers('partial');
        $this->saveGroupParticipants($anna, $bence, $csilla);
        $this->createBill(['type' => 'Gáz', 'total' => 10000, 'paidByUserId' => $anna->id]);

        Sanctum::actingAs($csilla->fresh());
        $split = $this->utilitySplit();
        $this->assertCount(1, $split['participants']);
        $this->assertSame($csilla->id, $split['participants'][0]['user_id']);
        $month = $split['open_months'][0];
        $this->assertCount(1, $month['participant_balances']);
        $this->assertSame(-5000.0, (float) $month['participant_balances'][0]['balance']);
        $this->assertCount(1, $month['transfers']);
        $this->assertSame($csilla->id, $month['transfers'][0]['from_user_id']);
        $this->assertCount(1, $month['breakdown'][0]['shares']);
        $this->assertSame($csilla->id, $month['breakdown'][0]['shares'][0]['user_id']);
    }

    public function test_settle_group_month_stores_participant_transfers(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);
        $this->createBill(['type' => 'Gáz', 'total' => 10000, 'paidByUserId' => $anna->id]);

        $response = $this->postJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 12,
        ])->assertOk()->json();

        $settlement = $response['settlement'];
        $this->assertSame(5000.0, (float) $settlement['amount']);
        $this->assertSame([[
            'from_participant_id' => 'u'.$csilla->id,
            'from_user_id' => $csilla->id,
            'from_name' => 'Csilla Teszt',
            'to_participant_id' => self::GROUP_ID,
            'to_user_id' => null,
            'to_name' => 'Közös kassza',
            'amount' => 5000.0,
        ]], array_map(fn (array $t) => [...$t, 'amount' => (float) $t['amount']], $settlement['transfers']));
        // Internal transfer between full members: no wallet transaction.
        $this->assertNull($settlement['transactionId']);
        $this->assertSame(0, Transaction::count());
        $this->assertSame([], $this->utilitySplit()['open_months']);

        $this->deleteJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 12,
        ])->assertOk();
        $this->assertSame(0, UtilitySettlement::count());
        $this->assertCount(1, $this->utilitySplit()['open_months']);
    }

    public function test_group_member_private_and_legacy_snapshot_bills_settle_exactly(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers('partial');
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // Shared 50/50 bills paid by the group, several with odd
        // totals. The first still carries a pre-group snapshot naming
        // Anna separately; she must settle through the group.
        $this->createBill([
            'type' => 'Csatorna', 'total' => 13345, 'paidByUserId' => $anna->id,
            'splitParticipants' => [
                ['userId' => $anna->id, 'percent' => 50],
                ['userId' => $csilla->id, 'percent' => 50],
            ],
        ]);
        $this->createBill(['type' => 'Víz', 'total' => 8023, 'paidByUserId' => $bence->id]);
        $this->createBill(['type' => 'Csatorna B', 'total' => 1561, 'paidByUserId' => $anna->id]);
        $this->createBill(['type' => 'Víz B', 'total' => 892, 'paidByUserId' => $bence->id]);
        $this->createBill(['type' => 'Gáz', 'total' => 21493, 'paidByUserId' => $anna->id]);
        // Shared bill paid by Csilla.
        $this->createBill(['type' => 'Biztosítás', 'total' => 10000, 'paidByUserId' => $csilla->id]);
        // Csilla's private cost, paid by the group.
        $this->createBill([
            'type' => 'Hulladék Csilla', 'total' => 3267, 'paidByUserId' => $bence->id,
            'splitRule' => 'household-private', 'privateOwnerUserId' => $csilla->id,
        ]);
        // Private costs of each side, paid by their own side. Anna's
        // is snapshotted as Anna alone at 100%: the group bears it,
        // with no separate Anna participant row.
        $this->createBill([
            'type' => 'Villany Anna', 'total' => 10823, 'paidByUserId' => $anna->id,
            'splitRule' => 'household-private', 'privateOwnerUserId' => $anna->id,
            'splitParticipants' => [['userId' => $anna->id, 'percent' => 100]],
        ]);
        $this->createBill([
            'type' => 'Villany Csilla', 'total' => 8119, 'paidByUserId' => $csilla->id,
            'splitRule' => 'household-private', 'privateOwnerUserId' => $csilla->id,
        ]);
        $this->createBill([
            'type' => 'Hulladék Anna', 'total' => 3267, 'paidByUserId' => $bence->id,
            'splitRule' => 'household-private', 'privateOwnerUserId' => $anna->id,
        ]);

        $month = $this->utilitySplit()['open_months'][0];

        // Exactly the two configured participants; no Anna row.
        $this->assertSame(
            [self::GROUP_ID, 'u'.$csilla->id],
            array_column($month['participant_balances'], 'participant_id'),
        );
        // Exact halves: shared paid by the group 45 314 / 2 = 22 657,
        // minus 5 000 (half of the bill Csilla paid), plus Csilla's
        // 3 267 private cost the group paid. The odd totals' exact
        // .5 halves must not round up per bill.
        $group = $this->balanceForParticipant($month, self::GROUP_ID);
        $csillaBalance = $this->balanceForParticipant($month, 'u'.$csilla->id);
        $this->assertSame(20924.0, (float) $group['balance']);
        $this->assertSame(-20924.0, (float) $csillaBalance['balance']);
        $this->assertSame(0.0, (float) $group['balance'] + (float) $csillaBalance['balance']);
        $this->assertSame([[
            'from_participant_id' => 'u'.$csilla->id,
            'from_user_id' => $csilla->id,
            'from_name' => 'Csilla Teszt',
            'to_participant_id' => self::GROUP_ID,
            'to_user_id' => null,
            'to_name' => 'Közös kassza',
            'amount' => 20924.0,
        ]], array_map(fn (array $t) => [...$t, 'amount' => (float) $t['amount']], $month['transfers']));

        // Every bill's shares sum exactly to its total; the odd
        // shared bill keeps exact halves and Anna's private cost is
        // borne by the group.
        $breakdown = collect($month['breakdown'])->keyBy('name');
        foreach ($breakdown as $item) {
            $this->assertSame(
                (float) $item['total'],
                round(array_sum(array_column($item['shares'], 'amount')), 2),
                $item['name'],
            );
        }
        $this->assertSame(
            [self::GROUP_ID => 6672.5, 'u'.$csilla->id => 6672.5],
            collect($breakdown['Csatorna']['shares'])
                ->mapWithKeys(fn (array $s) => [$s['participant_id'] => (float) $s['amount']])
                ->all(),
        );
        $this->assertSame(
            [self::GROUP_ID],
            array_column($breakdown['Villany Anna']['shares'], 'participant_id'),
        );

        // Settling stores the same amount and names the group, never
        // the generic household side.
        $settlement = $this->postJson('/api/utilities/settlement', [
            'year' => 2026, 'month' => 12,
        ])->assertOk()->json('settlement');
        $this->assertSame(20924.0, (float) $settlement['amount']);
        $this->assertSame('multi', $settlement['direction']);
        $this->assertSame('Közös kassza', $settlement['transfers'][0]['to_name']);
        $this->assertStringContainsString('Közös kassza', $settlement['summary']);
        $this->assertStringNotContainsString('Háztartás', $settlement['summary']);

        $listed = $this->getJson('/api/utilities')->assertOk()->json('settlements.0');
        $this->assertSame('Közös kassza', $listed['transfers'][0]['to_name']);
        $this->assertStringNotContainsString('Háztartás', $listed['summary']);
    }

    public function test_legacy_settlement_label_uses_group_name(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers('partial');
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // A settlement recorded before group participants: amount and
        // legacy direction only, no stored transfers.
        UtilitySettlement::create([
            'household_id' => $household->id,
            'year' => 2026, 'month' => 11,
            'amount' => 1234,
            'direction' => 'partner_pays_household',
            'settled_at' => '2026-11-20',
        ]);

        $settlement = $this->getJson('/api/utilities')->assertOk()->json('settlements.0');
        $this->assertSame('multi', $settlement['direction']);
        $this->assertSame(self::GROUP_ID, $settlement['transfers'][0]['to_participant_id']);
        $this->assertSame('Közös kassza', $settlement['transfers'][0]['to_name']);
        $this->assertStringContainsString('Közös kassza', $settlement['summary']);
        $this->assertStringNotContainsString('Háztartás', $settlement['summary']);
    }

    public function test_share_allocation_is_largest_remainder_in_cents(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // 5 cents split 50/50: exact shares are 2.5 cents each, so
        // the residual cent goes to the first participant in order
        // (deterministic largest remainder), not rounded up for both.
        $this->createBill(['type' => 'Apró', 'total' => 0.05, 'paidByUserId' => $anna->id]);

        $month = $this->utilitySplit()['open_months'][0];
        $shares = collect($month['breakdown'][0]['shares'])
            ->mapWithKeys(fn (array $s) => [$s['participant_id'] => (float) $s['amount']])
            ->all();
        $this->assertSame([self::GROUP_ID => 0.03, 'u'.$csilla->id => 0.02], $shares);
        $this->assertSame(0.02, (float) $this->balanceForParticipant($month, self::GROUP_ID)['balance']);
        $this->assertSame(-0.02, (float) $this->balanceForParticipant($month, 'u'.$csilla->id)['balance']);
        $this->assertSame(0.02, (float) $month['transfers'][0]['amount']);
    }

    public function test_remove_member_from_group_converts_to_person(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);

        $this->deleteJson('/api/household/members/'.$bence->id)->assertOk();

        // One group member left: the group becomes Anna standalone,
        // percents renormalized to 50/50.
        $this->assertSame([
            ['user_id' => $anna->id, 'percent' => 50],
            ['user_id' => $csilla->id, 'percent' => 50],
        ], $household->fresh()->utilitySplitParticipants());
    }

    public function test_remove_member_shrinks_larger_group(): void
    {
        $household = $this->makeHousehold();
        $anna = $this->makeUser($household, ['first_name' => 'Anna', 'last_name' => 'Teszt', 'role' => 'admin']);
        $bence = $this->makeUser($household, ['first_name' => 'Bence', 'last_name' => 'Teszt', 'role' => 'editor']);
        $denes = $this->makeUser($household, ['first_name' => 'Dénes', 'last_name' => 'Teszt', 'role' => 'editor']);
        $csilla = $this->makeUser($household, ['first_name' => 'Csilla', 'last_name' => 'Teszt', 'role' => 'editor']);
        Sanctum::actingAs($anna);

        $this->putJson('/api/household', [
            'utility_split_enabled' => true,
            'utilities_settings' => ['split_participants' => [
                [
                    'id' => self::GROUP_ID, 'name' => 'Közös kassza',
                    'member_user_ids' => [$anna->id, $bence->id, $denes->id], 'percent' => 60,
                ],
                ['user_id' => $csilla->id, 'percent' => 40],
            ]],
        ])->assertOk();

        UtilitySplitParticipants::removeParticipant($household->fresh(), $denes->id);

        $this->assertSame([
            [
                'id' => self::GROUP_ID, 'name' => 'Közös kassza',
                'member_user_ids' => [$anna->id, $bence->id], 'percent' => 60,
            ],
            ['user_id' => $csilla->id, 'percent' => 40],
        ], $household->fresh()->utilitySplitParticipants());
    }

    public function test_partial_conversion_extracts_member_from_group(): void
    {
        [$household, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);

        // Bence becomes the partial partner: he leaves the group
        // (Anna stays standalone) and joins as his own participant
        // with the partner percent, the rest scaled proportionally.
        $response = $this->putJson('/api/household/members/'.$bence->id, [
            'role' => 'partial',
            'permissions' => ['utilities'],
        ])->assertOk();

        $household->refresh();
        $this->assertSame($bence->id, (int) $household->utility_split_partner_id);
        $this->assertSame([
            ['user_id' => $anna->id, 'percent' => 25],
            ['user_id' => $csilla->id, 'percent' => 25],
            ['user_id' => $bence->id, 'percent' => 50],
        ], $household->utilitySplitParticipants());
    }

    public function test_clone_keeps_private_group_bearer(): void
    {
        [, $anna, $bence, $csilla] = $this->householdWithThreeMembers();
        $this->saveGroupParticipants($anna, $bence, $csilla);
        $this->createBill([
            'paidByUserId' => $anna->id,
            'splitRule' => 'household-private',
            'privateOwnerParticipant' => [
                'id' => self::GROUP_ID,
                'name' => 'Közös kassza',
                'memberUserIds' => [$anna->id, $bence->id],
            ],
        ]);

        $response = $this->postJson('/api/utilities/clone', [
            'month' => 1, 'year' => 2027,
        ])->assertOk()->json();

        $cloned = collect($response['bills'])
            ->first(fn ($b) => str_starts_with($b['dueDate'], '2027-01'));
        $this->assertNotNull($cloned);
        $this->assertSame([
            $this->groupSnapshot($anna, $bence),
            ['userId' => $csilla->id, 'percent' => 50],
        ], $cloned['splitParticipants']);
        $this->assertSame(self::GROUP_ID, $cloned['privateOwnerParticipant']['id']);
        $this->assertNull($cloned['privateOwnerUserId']);
    }
}
