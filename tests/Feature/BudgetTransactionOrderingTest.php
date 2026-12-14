<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class BudgetTransactionOrderingTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private function makeTransaction(
        Household $household,
        User $user,
        string $description,
        string $dueDate,
        string $createdAt,
    ): Transaction {
        $transaction = new Transaction;
        $transaction->forceFill([
            'household_id' => $household->id,
            'user_id' => $user->id,
            'wallet_id' => null,
            'type' => 'expense',
            'description' => $description,
            'category' => 'Teszt kategória',
            'amount' => 1000,
            'currency' => 'HUF',
            'due_date' => $dueDate,
            'paid_date' => null,
            'is_budget' => true,
            'is_reserve' => false,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $transaction;
    }

    /**
     * @return array<int, int>
     */
    private function listedTransactionIds(): array
    {
        $response = $this->getJson('/api/transactions')->assertOk();

        return collect($response->json('transactions'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function test_same_due_date_order_is_stable_after_editing_amount_and_paid_date(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        Sanctum::actingAs($user);

        $later = $this->makeTransaction($household, $user, 'Későbbi', '2026-12-20', '2026-12-01 08:00:00');
        $first = $this->makeTransaction($household, $user, 'Első', '2026-12-15', '2026-12-01 10:00:00');
        $second = $this->makeTransaction($household, $user, 'Második', '2026-12-15', '2026-12-01 09:00:00');
        $third = $this->makeTransaction($household, $user, 'Harmadik', '2026-12-15', '2026-12-01 09:00:00');
        $fourth = $this->makeTransaction($household, $user, 'Negyedik', '2026-12-15', '2026-12-01 11:00:00');
        $earlier = $this->makeTransaction($household, $user, 'Korábbi', '2026-12-10', '2026-12-01 08:00:00');

        // due_date desc, then created_at asc, then id asc for equal timestamps.
        $expectedOrder = [
            $later->id,
            $second->id,
            $third->id,
            $first->id,
            $fourth->id,
            $earlier->id,
        ];

        $this->assertSame($expectedOrder, $this->listedTransactionIds());

        $this->putJson("/api/transactions/{$first->id}", [
            'amount' => 12345,
            'paidDate' => '2026-12-14',
        ])->assertOk()
            ->assertJsonPath('paidDate', '2026-12-14');

        $this->assertSame($expectedOrder, $this->listedTransactionIds());
    }
}
