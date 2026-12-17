<?php

namespace App\Support;

/**
 * Canonical (generic) values for who paid a utility bill and how its cost
 * is split between the household and the utility-split partner.
 *
 * Older records stored person-specific values instead. Those legacy
 * strings are mapped to the generic ones here — this class is the only
 * place in the codebase that still knows them — so existing (encrypted)
 * data keeps working without a data migration: input accepts both forms,
 * writes always store the generic form, and reads normalize legacy
 * values to the generic form.
 */
class UtilitySplit
{
    /** The household side paid the bill. */
    public const PAID_BY_HOUSEHOLD = 'household';

    /** The utility-split partner paid the bill. */
    public const PAID_BY_PARTNER = 'partner';

    /**
     * Cost is split between household and partner by the bill's
     * partnerSharePercent snapshot (the partner's percentage share).
     */
    public const RULE_SHARED = 'shared';

    /** Partner share used when a bill/household has no stored ratio. */
    public const DEFAULT_PARTNER_SHARE_PERCENT = 50;

    /** Cost belongs entirely to the household side. */
    public const RULE_HOUSEHOLD_PRIVATE = 'household-private';

    /** Cost belongs entirely to the partner. */
    public const RULE_PARTNER_PRIVATE = 'partner-private';

    /** Legacy stored paid_by values => generic value. */
    private const LEGACY_PAID_BY = [
        'Mi' => self::PAID_BY_HOUSEHOLD,
        'Ildi' => self::PAID_BY_PARTNER,
    ];

    /** Legacy stored split_rule values => generic value. */
    private const LEGACY_SPLIT_RULE = [
        'dani-private' => self::RULE_HOUSEHOLD_PRIVATE,
        'ildi-private' => self::RULE_PARTNER_PRIVATE,
    ];

    /** All paid_by values accepted on input (generic + legacy). */
    public static function acceptedPaidByValues(): array
    {
        return [
            self::PAID_BY_HOUSEHOLD,
            self::PAID_BY_PARTNER,
            ...array_keys(self::LEGACY_PAID_BY),
        ];
    }

    /** All split_rule values accepted on input (generic + legacy). */
    public static function acceptedSplitRuleValues(): array
    {
        return [
            self::RULE_SHARED,
            self::RULE_HOUSEHOLD_PRIVATE,
            self::RULE_PARTNER_PRIVATE,
            ...array_keys(self::LEGACY_SPLIT_RULE),
        ];
    }

    /**
     * Normalize a paid_by value to its generic form. Null/empty and
     * unrecognized values mean "nobody recorded as payer" (null).
     */
    public static function normalizePaidBy(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (isset(self::LEGACY_PAID_BY[$value])) {
            return self::LEGACY_PAID_BY[$value];
        }

        return in_array($value, [self::PAID_BY_HOUSEHOLD, self::PAID_BY_PARTNER], true)
            ? $value
            : null;
    }

    /**
     * Normalize a split_rule value to its generic form. Null/empty and
     * unrecognized values fall back to the shared rule.
     */
    public static function normalizeSplitRule(?string $value): string
    {
        if ($value === null || $value === '') {
            return self::RULE_SHARED;
        }

        if (isset(self::LEGACY_SPLIT_RULE[$value])) {
            return self::LEGACY_SPLIT_RULE[$value];
        }

        return in_array($value, [
            self::RULE_SHARED,
            self::RULE_HOUSEHOLD_PRIVATE,
            self::RULE_PARTNER_PRIVATE,
        ], true) ? $value : self::RULE_SHARED;
    }

    /**
     * Effective partner share percent: legacy bills without a stored
     * snapshot (null/missing/non-numeric) count as the 50% default, and
     * stored values are clamped into the valid 0-100 range. Whole
     * percentages come back as int so the API shows 50, not 50.0.
     */
    public static function normalizePartnerSharePercent(mixed $value): int|float
    {
        if (! is_numeric($value)) {
            return self::DEFAULT_PARTNER_SHARE_PERCENT;
        }

        $percent = round(max(0.0, min(100.0, (float) $value)), 2);

        return floor($percent) === $percent ? (int) $percent : $percent;
    }

    /** The partner's share of a shared bill, rounded to fillér/cent. */
    public static function partnerShare(float $total, mixed $partnerSharePercent): float
    {
        return round($total * (float) self::normalizePartnerSharePercent($partnerSharePercent) / 100, 2);
    }

    /**
     * The household's share of a shared bill. Derived as the remainder
     * after the partner share so the two shares always sum to the total.
     */
    public static function householdShare(float $total, mixed $partnerSharePercent): float
    {
        return round($total - self::partnerShare($total, $partnerSharePercent), 2);
    }

    /**
     * Which side a payer person belongs to: the utility-split partner
     * pays as the partner side, every other household member as the
     * household side. No payer person means no side.
     */
    public static function sideForPayerUserId(?int $payerUserId, ?int $partnerId): ?string
    {
        if ($payerUserId === null) {
            return null;
        }

        return $partnerId !== null && $payerUserId === $partnerId
            ? self::PAID_BY_PARTNER
            : self::PAID_BY_HOUSEHOLD;
    }
}
