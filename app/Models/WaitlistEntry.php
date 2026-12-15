<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaitlistEntry extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'first_name', 'last_name', 'username', 'email', 'password_hash',
        'household_name', 'status', 'reviewed_by', 'reviewed_at',
        'created_user_id', 'created_household_id',
    ];

    protected $hidden = ['password_hash'];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function createdUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_user_id');
    }

    public function createdHousehold(): BelongsTo
    {
        return $this->belongsTo(Household::class, 'created_household_id');
    }
}
