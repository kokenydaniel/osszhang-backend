<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UtilityAgentReminder extends Model
{
    protected $fillable = [
        'household_id', 'utility_service_id', 'utility_agent_task_id',
        'encrypted_payload', 'remind_at', 'status',
    ];

    protected $casts = [
        'remind_at' => 'datetime',
        'utility_service_id' => 'integer',
        'utility_agent_task_id' => 'integer',
    ];

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
