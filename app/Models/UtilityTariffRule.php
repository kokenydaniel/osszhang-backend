<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class UtilityTariffRule extends Model
{
    protected $fillable = [
        'country', 'service_type', 'provider_name', 'contract_type', 'tariff_name',
        'effective_from', 'effective_to', 'status', 'source_name', 'source_url',
        'source_hash', 'last_checked_at', 'values', 'registry_key',
    ];

    protected $casts = [
        'effective_from' => 'date',
        'effective_to' => 'date',
        'last_checked_at' => 'datetime',
        'values' => 'array',
    ];

    public function sourceChecks(): HasMany
    {
        return $this->hasMany(UtilityTariffSourceCheck::class);
    }
}
