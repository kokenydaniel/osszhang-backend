<?php

namespace Tests\Feature;

use App\Models\LedgerEntry;
use App\Models\Saving;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class LedgerOrderingTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    public function test_entries_are_ordered_by_entry_date_not_recording_order(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);

        $transaction = new Transaction;
        $transaction->forceFill([
            'household_id' => $household->id,
            'user_id' => $user->id,
            'type' => 'expense',
            'description' => 'Tankolás',
            'category' => 'Autó',
            'amount' => 50000,
            'currency' => 'HUF',
            'due_date' => '2026-12-31',
            'is_budget' => true,
        ])->save();

        // Recorded on the 10th for the 10th, then backdated to the 5th:
        // the backdated entry must slot in by its date, not jump to the top.
        LedgerEntry::forceCreate([
            'transaction_id' => $transaction->id,
            'date' => '2026-12-10',
            'amount' => 1000,
            'reason' => 'Tizedikei',
            'created_at' => '2026-12-10 09:00:00',
            'updated_at' => '2026-12-10 09:00:00',
        ]);
        LedgerEntry::forceCreate([
            'transaction_id' => $transaction->id,
            'date' => '2026-12-05',
            'amount' => 2000,
            'reason' => 'Ötödikei, utólag rögzítve',
            'created_at' => '2026-12-10 10:00:00',
            'updated_at' => '2026-12-10 10:00:00',
        ]);

        $this->assertSame(
            ['2026-12-10', '2026-12-05'],
            $transaction->items()->pluck('date')->map(fn ($d) => (string) $d)->all(),
        );

        $saving = new Saving;
        $saving->forceFill([
            'household_id' => $household->id,
            'type' => Saving::TYPE_ACCOUNT,
            'institution' => 'Teszt bank',
            'currency' => 'HUF',
            'owner' => 'Teszt',
            'current_amount' => 0,
        ])->save();

        LedgerEntry::forceCreate([
            'saving_id' => $saving->id,
            'date' => '2026-12-10',
            'amount' => 1000,
            'reason' => 'Tizedikei',
            'created_at' => '2026-12-10 09:00:00',
            'updated_at' => '2026-12-10 09:00:00',
        ]);
        LedgerEntry::forceCreate([
            'saving_id' => $saving->id,
            'date' => '2026-12-05',
            'amount' => 2000,
            'reason' => 'Ötödikei, utólag rögzítve',
            'created_at' => '2026-12-10 10:00:00',
            'updated_at' => '2026-12-10 10:00:00',
        ]);

        $this->assertSame(
            ['2026-12-10', '2026-12-05'],
            $saving->ledger()->pluck('date')->map(fn ($d) => (string) $d)->all(),
        );
    }
}
