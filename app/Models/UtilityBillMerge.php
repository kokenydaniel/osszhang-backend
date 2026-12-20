<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One user-confirmed merge of a duplicate utility bill into the bill
 * the user chose to keep. The encrypted snapshot holds both bills'
 * full pre-merge rows and the kept bill's post-merge row, which is
 * what makes the merge exactly reversible (and lets undo refuse to
 * overwrite edits made after the merge).
 */
class UtilityBillMerge extends Model
{
    protected $fillable = [
        'household_id', 'keep_utility_id', 'duplicate_utility_id',
        'actor_user_id', 'encrypted_snapshot', 'undone_at',
    ];

    protected $hidden = ['encrypted_snapshot'];

    protected $casts = [
        'household_id' => 'integer',
        'keep_utility_id' => 'integer',
        'duplicate_utility_id' => 'integer',
        'actor_user_id' => 'integer',
        'undone_at' => 'datetime',
    ];

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
