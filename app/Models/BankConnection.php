<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankConnection extends Model
{
    public const PROVIDER_ENABLE_BANKING = 'enable_banking';

    public const STATUS_NOT_CONNECTED = 'not_connected';

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_ERROR = 'error';

    public const STATUS_DISCONNECTED = 'disconnected';

    protected $fillable = [
        'household_id',
        'wallet_id',
        'provider',
        'aspsp_name',
        'aspsp_country',
        'session_id',
        'account_uid',
        'account_currency',
        'consent_valid_until',
        'last_synced_at',
        'last_balance_amount',
        'balance_type',
        'balance_reference_date',
        'manual_override',
        'status',
        'last_error_code',
        'expiry_reminded_for',
        'expiry_reminder_threshold',
    ];

    /**
     * Bank identifiers never leave the backend, not even encrypted.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'session_id',
        'account_uid',
    ];

    protected function casts(): array
    {
        return [
            'session_id' => 'encrypted',
            'account_uid' => 'encrypted',
            'consent_valid_until' => 'datetime',
            'last_synced_at' => 'datetime',
            'last_balance_amount' => 'decimal:2',
            'balance_reference_date' => 'date',
            'manual_override' => 'boolean',
            'expiry_reminded_for' => 'date',
            'expiry_reminder_threshold' => 'integer',
        ];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function scopeForHousehold(Builder $query, int $householdId): Builder
    {
        return $query->where('household_id', $householdId);
    }

    public function isConsentExpired(): bool
    {
        return $this->consent_valid_until !== null
            && $this->consent_valid_until->isPast();
    }

    /**
     * Connected enough that a manual balance edit must pin the override
     * (otherwise the next sync would silently overwrite the edit).
     */
    public function isActive(): bool
    {
        return $this->session_id !== null
            && $this->account_uid !== null
            && in_array($this->status, [
                self::STATUS_CONNECTED,
                self::STATUS_ERROR,
                self::STATUS_EXPIRED,
            ], true);
    }
}
