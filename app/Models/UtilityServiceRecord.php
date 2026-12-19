<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One utility contract/service (gas, water, electricity, solar, ...).
 * Named *Record because App\Services\UtilityService is the bill service.
 * Contract details are in encrypted_payload; see UtilityServiceManager.
 */
class UtilityServiceRecord extends Model
{
    protected $table = 'utility_services';

    protected $fillable = ['household_id', 'service_type', 'encrypted_payload'];

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
