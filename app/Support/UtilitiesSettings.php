<?php

namespace App\Support;

class UtilitiesSettings
{
    public static function defaults(): array
    {
        return config('utilities.module_defaults', []);
    }

    public static function resolve(?array $stored): array
    {
        $defaults = self::defaults();

        if (! is_array($stored)) {
            $stored = [];
        }

        $payerId = $stored['default_payer_user_id'] ?? $defaults['default_payer_user_id'] ?? null;
        $payerId = $payerId === null || $payerId === '' ? null : (int) $payerId;
        if ($payerId !== null && $payerId <= 0) {
            $payerId = null;
        }

        return [
            'clone_from_previous_month' => array_key_exists('clone_from_previous_month', $stored)
                ? (bool) $stored['clone_from_previous_month']
                : (bool) ($defaults['clone_from_previous_month'] ?? true),
            'settlement_auto_suggest' => array_key_exists('settlement_auto_suggest', $stored)
                ? (bool) $stored['settlement_auto_suggest']
                : (bool) ($defaults['settlement_auto_suggest'] ?? true),
            'default_payer_user_id' => $payerId,
            // Default ratio for new shared bills; each bill snapshots it
            // at creation, so changing this never rewrites history.
            'partner_share_percent' => UtilitySplit::normalizePartnerSharePercent(
                $stored['partner_share_percent'] ?? $defaults['partner_share_percent'] ?? null,
            ),
            // Stored multi-participant default list ([{user_id, percent}]
            // summing to 100). Empty means unset: Household derives the
            // two-person default from the legacy partner setup instead.
            'split_participants' => UtilitySplitParticipants::normalizeStored(
                $stored['split_participants'] ?? null,
            ),
        ];
    }
}
