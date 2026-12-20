<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UtilityDocumentExtraction extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_ATTACHED = 'attached';

    protected $fillable = [
        'household_id', 'user_id', 'attachment_id', 'utility_id', 'status', 'model',
        'disk', 'path', 'original_name', 'mime', 'size_bytes',
        'scan_status', 'scan_checked_at', 'content_hash',
        'encrypted_payload', 'previous_bill_encrypted_payload',
    ];

    protected $hidden = ['encrypted_payload', 'previous_bill_encrypted_payload'];

    protected $casts = [
        'scan_checked_at' => 'datetime',
        'size_bytes' => 'integer',
        'utility_id' => 'integer',
    ];

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function attachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class);
    }
}
