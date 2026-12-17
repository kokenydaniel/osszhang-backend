<?php

namespace App\Services;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\UtilitySettlement;

class UtilitySettlementService
{
    public function __construct(
        private readonly EncryptedRecordService $crypto,
    ) {}

    public function revert(UtilitySettlement $settlement, Household $household, bool $deleteTransaction = true): void
    {
        $resolved = $this->crypto->settlementResolved($settlement, $household);
        $amount = (float) ($resolved['amount'] ?? 0);
        $direction = (string) ($resolved['direction'] ?? $settlement->direction);

        if (isset($resolved['boundary_amount']) && is_numeric($resolved['boundary_amount'])) {
            // Multi settlements record their exact signed wallet
            // effect (zero when every transfer was internal).
            $boundaryAmount = (float) $resolved['boundary_amount'];
            if ($boundaryAmount != 0.0) {
                $this->crypto->adjustManualBalance($household, -$boundaryAmount);
            }
        } elseif ($direction === 'partner_pays_household') {
            $this->crypto->adjustManualBalance($household, -$amount);
        } elseif ($direction === 'multi') {
            // No recorded wallet effect to reverse.
        } else {
            $this->crypto->adjustManualBalance($household, $amount);
        }

        if ($deleteTransaction && $settlement->transaction_id) {
            Transaction::where('household_id', $household->id)
                ->where('id', $settlement->transaction_id)
                ->delete();
        }

        $settlement->delete();
    }
}
