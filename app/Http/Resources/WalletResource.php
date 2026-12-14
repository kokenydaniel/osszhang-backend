<?php

namespace App\Http\Resources;

use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'household_id' => $this->household_id,
            'householdId' => $this->household_id,
            'name' => $this->name,
            'owner_id' => $this->owner_id,
            'ownerId' => $this->owner_id,
            'is_shared' => $this->is_shared,
            'isShared' => $this->is_shared,
            'manual_balance' => (float) ($this->manual_balance ?? 0),
            'manualBalance' => (float) ($this->manual_balance ?? 0),
            // Bank-sync mirror: manual_balance stays the effective figure;
            // these say where it came from and what the bank last said.
            'bank_balance' => $this->bank_balance !== null ? (float) $this->bank_balance : null,
            'bankBalance' => $this->bank_balance !== null ? (float) $this->bank_balance : null,
            'bank_balance_synced_at' => $this->bank_balance_synced_at?->toIso8601String(),
            'bankBalanceSyncedAt' => $this->bank_balance_synced_at?->toIso8601String(),
            'balance_source' => $this->balance_source ?? 'manual',
            'balanceSource' => $this->balance_source ?? 'manual',
            'manual_override' => (bool) ($this->manual_override ?? false),
            'manualOverride' => (bool) ($this->manual_override ?? false),
        ];
    }
}
