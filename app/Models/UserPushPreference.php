<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserPushPreference extends Model
{
    public const CATEGORIES = ['budget', 'utilities', 'meters', 'debts', 'insurance'];

    protected $fillable = [
        'user_id',
        'enabled',
        'budget',
        'utilities',
        'meters',
        'debts',
        'insurance',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'budget' => 'boolean',
        'utilities' => 'boolean',
        'meters' => 'boolean',
        'debts' => 'boolean',
        'insurance' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Preferences for a user who never opted in: everything off overall,
     * categories preset to on so enabling is a single switch.
     *
     * @return array{enabled: bool, budget: bool, utilities: bool, meters: bool, debts: bool, insurance: bool}
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'budget' => true,
            'utilities' => true,
            'meters' => true,
            'debts' => true,
            'insurance' => true,
        ];
    }

    /**
     * @return array{enabled: bool, budget: bool, utilities: bool, meters: bool, debts: bool, insurance: bool}
     */
    public function toPreferencesArray(): array
    {
        return [
            'enabled' => (bool) $this->enabled,
            'budget' => (bool) ($this->budget ?? true),
            'utilities' => (bool) $this->utilities,
            'meters' => (bool) $this->meters,
            'debts' => (bool) $this->debts,
            'insurance' => (bool) $this->insurance,
        ];
    }
}
