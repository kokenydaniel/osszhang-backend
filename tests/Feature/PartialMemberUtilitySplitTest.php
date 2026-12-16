<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilitySettlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class PartialMemberUtilitySplitTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    /** @return array{0: Household, 1: User} household and its admin */
    private function householdWithAdmin(array $householdOverrides = []): array
    {
        $household = $this->makeHousehold($householdOverrides);
        $admin = $this->makeUser($household, [
            'first_name' => 'Tulaj',
            'last_name' => 'Teszt',
            'role' => 'admin',
        ]);
        Sanctum::actingAs($admin);

        return [$household, $admin];
    }

    private function createBill(array $overrides = []): array
    {
        return $this->postJson('/api/utilities', array_merge([
            'type' => 'Áram',
            'total' => 20000,
            'dueDate' => '2026-11-15',
            'paidDate' => '2026-11-14',
            'paidBy' => 'household',
            'splitRule' => 'shared',
        ], $overrides))->assertCreated()->json();
    }

    public function test_update_member_to_partial_forces_utilities_permission_and_configures_partner(): void
    {
        [$household] = $this->householdWithAdmin();
        $member = $this->makeUser($household, [
            'first_name' => 'Részleges',
            'last_name' => 'Tag',
            'role' => 'editor',
            'permissions' => ['budget', 'utilities', 'meters'],
        ]);

        $this->putJson('/api/household/members/'.$member->id, [
            'role' => 'partial',
            'permissions' => ['budget', 'utilities', 'meters'],
        ])->assertOk()
            ->assertJsonPath('role', 'partial')
            ->assertJsonPath('permissions', ['utilities']);

        $household->refresh();
        $this->assertSame($member->id, (int) $household->utility_split_partner_id);
        $this->assertTrue((bool) $household->utility_split_enabled);
    }

    public function test_add_member_partial_forces_utilities_permission_and_configures_partner(): void
    {
        [$household] = $this->householdWithAdmin();

        $response = $this->postJson('/api/household/members', [
            'first_name' => 'Új',
            'last_name' => 'Részleges',
            'username' => 'uj_reszleges',
            'password' => 'hosszu-jelszo-123',
            'role' => 'partial',
            'permissions' => ['budget', 'utilities'],
        ])->assertCreated()
            ->assertJsonPath('role', 'partial')
            ->assertJsonPath('permissions', ['utilities']);

        $household->refresh();
        $this->assertSame($response->json('id'), (int) $household->utility_split_partner_id);
        $this->assertTrue((bool) $household->utility_split_enabled);
    }

    public function test_second_partial_member_is_rejected_while_partner_spot_is_taken(): void
    {
        [$household] = $this->householdWithAdmin();
        $partner = $this->makeUser($household, ['role' => 'partial', 'permissions' => ['utilities']]);
        $household->update([
            'utility_split_partner_id' => $partner->id,
            'utility_split_enabled' => true,
        ]);
        $member = $this->makeUser($household, ['role' => 'editor']);

        $this->putJson('/api/household/members/'.$member->id, ['role' => 'partial'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->assertSame('editor', $member->fresh()->role);
        $this->assertSame($partner->id, (int) $household->fresh()->utility_split_partner_id);
    }

    public function test_partial_member_role_change_away_clears_partner_and_disables_split(): void
    {
        [$household] = $this->householdWithAdmin();
        $partner = $this->makeUser($household, ['role' => 'partial', 'permissions' => ['utilities']]);
        $household->update([
            'utility_split_partner_id' => $partner->id,
            'utility_split_enabled' => true,
        ]);

        $this->putJson('/api/household/members/'.$partner->id, ['role' => 'reader'])
            ->assertOk()
            ->assertJsonPath('role', 'reader');

        $household->refresh();
        $this->assertNull($household->utility_split_partner_id);
        $this->assertFalse((bool) $household->utility_split_enabled);
    }

    public function test_invite_accept_partial_configures_partner_when_spot_is_free(): void
    {
        [$household] = $this->householdWithAdmin();

        $token = $this->postJson('/api/household/invitations', [
            'email' => 'reszleges@pelda.hu',
            'role' => 'partial',
        ])->assertCreated()->json('token');

        $this->postJson('/api/invitations/'.$token.'/accept', [
            'first_name' => 'Rész',
            'last_name' => 'Leges',
            'email' => 'reszleges@pelda.hu',
            'password' => 'hosszu-jelszo-123',
            'password_confirmation' => 'hosszu-jelszo-123',
        ])->assertOk()->assertJsonPath('user.role', 'partial');

        $partial = User::where('email', 'reszleges@pelda.hu')->firstOrFail();
        $household->refresh();
        $this->assertSame($partial->id, (int) $household->utility_split_partner_id);
        $this->assertTrue((bool) $household->utility_split_enabled);
    }

    public function test_legacy_paid_by_and_split_rule_input_is_normalized_to_generic(): void
    {
        $this->householdWithAdmin();

        // Legacy stored/input values (pre-generic) must still be accepted
        // and come back in the generic form.
        $bill = $this->createBill(['paidBy' => 'Mi', 'splitRule' => 'dani-private']);
        $this->assertSame('household', $bill['paidBy']);
        $this->assertSame('household-private', $bill['splitRule']);

        $updated = $this->putJson('/api/utilities/'.$bill['id'], [
            'paidBy' => 'Ildi',
            'splitRule' => 'ildi-private',
        ])->assertOk()->json();
        $this->assertSame('partner', $updated['paidBy']);
        $this->assertSame('partner-private', $updated['splitRule']);

        // A bill stored with legacy column values (no encrypted payload)
        // also reads back generically, without any data migration.
        $household = Household::firstOrFail();
        Utility::create([
            'household_id' => $household->id,
            'type' => 'Víz',
            'total' => 9000,
            'due_date' => '2026-10-20',
            'paid_date' => '2026-10-19',
            'paid_by' => 'Ildi',
            'split_rule' => 'ildi-private',
        ]);

        $bills = collect($this->getJson('/api/utilities')->assertOk()->json('bills'));
        $legacy = $bills->firstWhere('type', 'Víz');
        $this->assertSame('partner', $legacy['paidBy']);
        $this->assertSame('partner-private', $legacy['splitRule']);
    }

    public function test_legacy_template_split_rule_is_normalized_to_generic(): void
    {
        $this->householdWithAdmin();

        $this->putJson('/api/household', [
            'utility_templates' => [
                ['type' => 'Internet', 'total' => 8990, 'due_day' => 5, 'split_rule' => 'dani-private'],
                ['type' => 'Áram', 'total' => 18000, 'due_day' => 15, 'split_rule' => 'partner-private'],
            ],
        ])->assertOk()
            ->assertJsonPath('utility_templates.0.split_rule', 'household-private')
            ->assertJsonPath('utility_templates.1.split_rule', 'partner-private');
    }

    /** Household with an enabled split and a partial partner; admin acting. */
    private function householdWithUtilitySplit(): array
    {
        [$household, $admin] = $this->householdWithAdmin();
        $partner = $this->makeUser($household, [
            'first_name' => 'Partner',
            'last_name' => 'Teszt',
            'role' => 'partial',
            'permissions' => ['utilities'],
        ]);
        $household->update([
            'utility_split_partner_id' => $partner->id,
            'utility_split_enabled' => true,
        ]);

        return [$household, $admin, $partner];
    }

    public function test_settlements_payload_includes_utility_split_open_months(): void
    {
        [$household, , $partner] = $this->householdWithUtilitySplit();

        // October: partner paid a shared bill -> household owes half.
        $this->createBill([
            'type' => 'Gáz', 'total' => 8000,
            'dueDate' => '2026-10-10', 'paidDate' => '2026-10-09',
            'paidBy' => 'partner',
        ]);
        // November: household paid a shared bill -> partner owes half.
        $this->createBill(['total' => 20000]);
        // December: already settled, must be excluded.
        $this->createBill([
            'type' => 'Víz', 'total' => 30000,
            'dueDate' => '2026-12-20', 'paidDate' => '2026-12-19',
        ]);
        UtilitySettlement::create([
            'household_id' => $household->id,
            'year' => 2026,
            'month' => 12,
            'amount' => 15000,
            'direction' => 'partner_pays_household',
            'settled_at' => '2026-12-21',
        ]);

        $split = $this->getJson('/api/settlements')->assertOk()->json('utility_split');

        $this->assertTrue($split['enabled']);
        $this->assertSame($partner->id, $split['partner']['id']);
        $this->assertSame('Partner Teszt', $split['partner']['name']);
        $this->assertCount(2, $split['open_months']);

        $this->assertSame(2026, $split['open_months'][0]['year']);
        $this->assertSame(10, $split['open_months'][0]['month']);
        $this->assertSame(-4000.0, (float) $split['open_months'][0]['net_amount']);
        $this->assertSame(0.0, (float) $split['open_months'][0]['partner_owes']);
        $this->assertSame(4000.0, (float) $split['open_months'][0]['household_owes']);

        $this->assertSame(11, $split['open_months'][1]['month']);
        $this->assertSame(10000.0, (float) $split['open_months'][1]['net_amount']);
        $this->assertSame(10000.0, (float) $split['open_months'][1]['partner_owes']);
        $this->assertSame(0.0, (float) $split['open_months'][1]['household_owes']);

        $this->assertSame(6000.0, (float) $split['total_net_amount']);
    }

    public function test_partial_member_sees_only_utility_split_in_settlements(): void
    {
        [, $admin, $partner] = $this->householdWithUtilitySplit();
        $this->createBill(['total' => 20000]);

        Sanctum::actingAs($partner);

        $payload = $this->getJson('/api/settlements')->assertOk()->json();
        $this->assertSame([], $payload['balances']);
        $this->assertSame([], $payload['history']);
        $this->assertSame('fully_shared', $payload['sharing']['mode']);
        $this->assertTrue($payload['utility_split']['enabled']);
        $this->assertSame($partner->id, $payload['utility_split']['partner']['id']);
        $this->assertCount(1, $payload['utility_split']['open_months']);
        $this->assertSame(10000.0, (float) $payload['utility_split']['total_net_amount']);

        // Recording a settlement stays forbidden for partial members.
        $this->postJson('/api/settlements', [
            'fromUserId' => $partner->id,
            'toUserId' => $admin->id,
            'amount' => 10000,
        ])->assertForbidden();
    }
}
