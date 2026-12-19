<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UtilityAgentTask extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_SNOOZED = 'snoozed';

    protected $fillable = [
        'household_id', 'utility_service_id', 'type', 'fingerprint', 'status',
        'encrypted_payload', 'snoozed_until', 'decided_by', 'decided_at', 'pushed_at',
    ];

    protected $casts = [
        'snoozed_until' => 'datetime',
        'decided_at' => 'datetime',
        'pushed_at' => 'datetime',
        'utility_service_id' => 'integer',
    ];

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
