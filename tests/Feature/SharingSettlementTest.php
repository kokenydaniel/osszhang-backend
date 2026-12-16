<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class SharingSettlementTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    /** @return array{0: Household, 1: User, 2: User} household, partner A (admin), partner B (editor) */
    private function householdWithTwoMembers(): array
    {
        $household = $this->makeHousehold();
        $a = $this->makeUser($household, ['first_name' => 'Partner', 'last_name' => 'A', 'role' => 'admin']);
        $b = $this->makeUser($household, ['first_name' => 'Partner', 'last_name' => 'B', 'role' => 'editor']);
        Sanctum::actingAs($a);

        return [$household, $a, $b];
    }

    private function createPaidExpense(array $overrides = []): array
    {
        return $this->postJson('/api/transactions', array_merge([
            'type' => 'expense',
            'description' => 'Teszt kiadás',
            'category' => 'Élelmiszer',
            'amount' => 60000,
            'dueDate' => '2026-12-10',
            'paidDate' => '2026-12-10',
        ], $overrides))->assertCreated()->json();
    }

    private function balances(): array
    {
        return $this->getJson('/api/settlements')->assertOk()->json('balances');
    }

    public function test_fully_shared_default_is_unchanged(): void
    {
        $this->householdWithTwoMembers();

        $this->getJson('/api/household/sharing')->assertOk()
            ->assertJsonPath('mode', 'fully_shared')
            ->assertJsonPath('category_rules', [])
            ->assertJsonPath('member_incomes', [])
            ->assertJsonPath('fixed_contributions', []);

        $tx = $this->createPaidExpense();
        $this->assertNull($tx['payerUserId']);
        $this->assertNull($tx['sharingRule']);
        $this->assertNull($tx['bearerShares']);

        $this->getJson('/api/settlements')->assertOk()
            ->assertJsonPath('balances', [])
            ->assertJsonPath('history', [])
            ->assertJsonPath('sharing.mode', 'fully_shared');
    }

    public function test_equal_split_nets_to_difference(): void
    {
        [, $a, $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();

        $first = $this->createPaidExpense(['amount' => 60000]);
        $this->assertSame($a->id, $first['payerUserId']);
        $this->assertSame('equal', $first['sharingRule']);
        $this->assertSame(60000.0, (float) collect($first['bearerShares'])->sum('amount'));

        $this->createPaidExpense(['amount' => 40000, 'payerUserId' => $b->id]);

        $balances = $this->balances();
        $this->assertCount(1, $balances);
        $this->assertSame($b->id, $balances[0]['from_user_id']);
        $this->assertSame($a->id, $balances[0]['to_user_id']);
        $this->assertSame(10000.0, (float) $balances[0]['amount']);
        $this->assertSame('Partner B', $balances[0]['from_name']);
        $this->assertSame('Partner A', $balances[0]['to_name']);
    }

    public function test_income_rule_by_category_is_proportional(): void
    {
        [, $a, $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', [
            'mode' => 'separate',
            'category_rules' => ['Lakáshitel' => 'income'],
            'member_incomes' => [(string) $a->id => 600000, (string) $b->id => 400000],
        ])->assertOk();

        $tx = $this->createPaidExpense([
            'description' => 'Havi törlesztő',
            'category' => 'Lakáshitel',
            'amount' => 120000,
            'payerUserId' => $a->id,
        ]);
        $this->assertSame('income', $tx['sharingRule']);
        $shares = collect($tx['bearerShares'])->keyBy('user_id');
        $this->assertSame(72000.0, (float) $shares[$a->id]['amount']);
        $this->assertSame(48000.0, (float) $shares[$b->id]['amount']);

        $balances = $this->balances();
        $this->assertCount(1, $balances);
        $this->assertSame($b->id, $balances[0]['from_user_id']);
        $this->assertSame(48000.0, (float) $balances[0]['amount']);
    }

    public function test_income_rule_without_incomes_falls_back_to_equal(): void
    {
        [, $a, $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();

        $tx = $this->createPaidExpense(['amount' => 50000, 'sharingRule' => 'income']);
        $shares = collect($tx['bearerShares'])->keyBy('user_id');
        $this->assertSame(25000.0, (float) $shares[$a->id]['amount']);
        $this->assertSame(25000.0, (float) $shares[$b->id]['amount']);
    }

    public function test_fixed_contributions_are_proportional(): void
    {
        [, $a, $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', [
            'mode' => 'partial',
            'category_rules' => ['Rezsi' => 'fixed'],
            'fixed_contributions' => [(string) $a->id => 70000, (string) $b->id => 30000],
        ])->assertOk();

        $tx = $this->createPaidExpense(['category' => 'Rezsi', 'amount' => 100000]);
        $this->assertSame('fixed', $tx['sharingRule']);
        $shares = collect($tx['bearerShares'])->keyBy('user_id');
        $this->assertSame(70000.0, (float) $shares[$a->id]['amount']);
        $this->assertSame(30000.0, (float) $shares[$b->id]['amount']);

        $balances = $this->balances();
        $this->assertCount(1, $balances);
        $this->assertSame($b->id, $balances[0]['from_user_id']);
        $this->assertSame(30000.0, (float) $balances[0]['amount']);
    }

    public function test_own_rule_and_private_wallet_are_excluded(): void
    {
        [$household, $a] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();

        $own = $this->createPaidExpense(['amount' => 50000, 'sharingRule' => 'own']);
        $this->assertSame([['user_id' => $a->id, 'amount' => 50000.0]], collect($own['bearerShares'])
            ->map(fn ($s) => ['user_id' => $s['user_id'], 'amount' => (float) $s['amount']])->all());
        $this->assertSame([], $this->balances());

        $privateWallet = Wallet::create([
            'household_id' => $household->id,
            'name' => 'Saját kassza',
            'owner_id' => $a->id,
            'is_shared' => false,
        ]);
        $private = $this->createPaidExpense(['amount' => 80000, 'walletId' => $privateWallet->id]);
        $this->assertNull($private['payerUserId']);
        $this->assertNull($private['bearerShares']);
        $this->assertSame([], $this->balances());
    }

    public function test_marking_settled_zeroes_balance_without_creating_transaction(): void
    {
        [, $a, $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();
        $this->createPaidExpense(['amount' => 60000]);

        $balances = $this->balances();
        $this->assertSame(30000.0, (float) $balances[0]['amount']);

        $transactionCount = Transaction::count();
        $this->postJson('/api/settlements', [
            'fromUserId' => $b->id,
            'toUserId' => $a->id,
            'amount' => 30000,
            'note' => 'Elszámolva',
        ])->assertCreated()->assertJsonPath('balances', []);

        $this->assertSame($transactionCount, Transaction::count());
        $this->assertSame([], $this->balances());

        $history = $this->getJson('/api/settlements')->assertOk()->json('history');
        $this->assertCount(1, $history);
        $this->assertSame($b->id, $history[0]['from_user_id']);
        $this->assertSame($a->id, $history[0]['to_user_id']);
        $this->assertSame(30000.0, (float) $history[0]['amount']);
        $this->assertSame('Elszámolva', $history[0]['note']);
    }

    public function test_update_recomputes_shares(): void
    {
        [, $a, $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();
        $tx = $this->createPaidExpense(['amount' => 60000]);

        $updated = $this->putJson('/api/transactions/'.$tx['id'], ['amount' => 80000])
            ->assertOk()->json();
        $shares = collect($updated['bearerShares'])->keyBy('user_id');
        $this->assertSame(40000.0, (float) $shares[$a->id]['amount']);
        $this->assertSame(40000.0, (float) $shares[$b->id]['amount']);

        $balances = $this->balances();
        $this->assertSame(40000.0, (float) $balances[0]['amount']);
    }

    public function test_unpaid_expense_does_not_count_until_paid(): void
    {
        [, , $b] = $this->householdWithTwoMembers();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();

        $tx = $this->createPaidExpense(['amount' => 60000, 'paidDate' => null]);
        $this->assertNotNull($tx['bearerShares']);
        $this->assertSame([], $this->balances());

        $this->putJson('/api/transactions/'.$tx['id'], ['paidDate' => '2026-12-11'])->assertOk();
        $balances = $this->balances();
        $this->assertCount(1, $balances);
        $this->assertSame($b->id, $balances[0]['from_user_id']);
        $this->assertSame(30000.0, (float) $balances[0]['amount']);
    }

    public function test_partial_member_is_blocked(): void
    {
        [$household, , $b] = $this->householdWithTwoMembers();
        $household->update(['utility_split_enabled' => false, 'utility_split_partner_id' => null]);
        $partial = $this->makeUser($household, ['role' => 'partial', 'permissions' => ['utilities']]);
        Sanctum::actingAs($partial);

        // Settlements are readable, but only the utility-split part:
        // sharing balances and history stay empty for partial members.
        $this->getJson('/api/settlements')->assertOk()
            ->assertJsonPath('balances', [])
            ->assertJsonPath('history', [])
            ->assertJsonPath('utility_split.enabled', false)
            ->assertJsonPath('utility_split.open_months', []);
        $this->getJson('/api/household/sharing')->assertForbidden();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertForbidden();
        $this->postJson('/api/settlements', [
            'fromUserId' => $partial->id, 'toUserId' => $b->id, 'amount' => 1000,
        ])->assertForbidden();
    }

    public function test_cross_household_payer_and_member_settings_are_rejected(): void
    {
        [, $a] = $this->householdWithTwoMembers();
        $otherHousehold = $this->makeHousehold();
        $outsider = $this->makeUser($otherHousehold);

        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();
        $this->postJson('/api/transactions', [
            'type' => 'expense',
            'description' => 'Teszt kiadás',
            'category' => 'Élelmiszer',
            'amount' => 10000,
            'dueDate' => '2026-12-10',
            'paidDate' => '2026-12-10',
            'payerUserId' => $outsider->id,
        ])->assertStatus(422)->assertJsonValidationErrors('payerUserId');

        $this->putJson('/api/household/sharing', [
            'member_incomes' => [(string) $outsider->id => 100000],
        ])->assertStatus(422)->assertJsonValidationErrors('member_incomes');

        $this->putJson('/api/household/sharing', [
            'category_rules' => ['Élelmiszer' => 'bogus'],
        ])->assertStatus(422)->assertJsonValidationErrors('category_rules');

        $this->postJson('/api/settlements', [
            'fromUserId' => $outsider->id, 'toUserId' => $a->id, 'amount' => 1000,
        ])->assertStatus(422)->assertJsonValidationErrors('fromUserId');
    }
}
