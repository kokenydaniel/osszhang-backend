<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PushNotificationDelivery extends Model
{
    public const TYPE_DAILY_SUMMARY = 'daily_summary';

    public const TYPE_DEADLINE_UPCOMING_3 = 'deadline_upcoming_3';

    public const TYPE_DEADLINE_DUE_TODAY = 'deadline_due_today';

    public const TYPE_DEADLINE_OVERDUE_1 = 'deadline_overdue_1';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'local_date',
        'summary_type',
        'status',
        'categories',
        'subscription_count',
        'sent_count',
        'failed_count',
        'sent_at',
    ];

    protected $casts = [
        'local_date' => 'date',
        'categories' => 'array',
        'subscription_count' => 'integer',
        'sent_count' => 'integer',
        'failed_count' => 'integer',
        'sent_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
