<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UtilityTariffSourceCheck extends Model
{
    protected $fillable = [
        'utility_tariff_rule_id', 'source_url', 'content_hash', 'status', 'checked_at',
    ];

    protected $casts = [
        'checked_at' => 'datetime',
    ];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(UtilityTariffRule::class, 'utility_tariff_rule_id');
    }
}
