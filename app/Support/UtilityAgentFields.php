<?php

namespace App\Support;

/**
 * Shared field definitions for the unified utilities + meters agent:
 * service types, meter roles, settlement modes and the extra bill
 * fields that link a bill to a service/meter/document and carry its
 * period, consumption and tariff breakdown. Extra bill values are
 * stored in the bill's encrypted payload; only the link ids are plain
 * columns. Legacy bills simply have none of these keys and read as null.
 */
final class UtilityAgentFields
{
    public const SERVICE_TYPES = ['gas', 'water', 'electricity', 'solar', 'other'];

    public const METER_ROLES = ['main', 'import', 'export', 'production'];

    public const SETTLEMENT_MODES = ['advance', 'actual', 'annual_settlement', 'prepaid', 'szaldo', 'brutto', 'other'];

    /** camelCase API field => kind, for the extra UtilityBill fields. */
    public const BILL_FIELDS = [
        'periodStart' => 'date',
        'periodEnd' => 'date',
        'consumptionQuantity' => 'number',
        // Advance/partial-bill quantity: billed quantity, not a reading.
        'advanceQuantity' => 'number',
        'consumptionUnit' => 'string',
        'importQuantity' => 'number',
        'exportQuantity' => 'number',
        'productionQuantity' => 'number',
        'selfConsumptionQuantity' => 'number',
        'tariffName' => 'string',
        'settlementMode' => 'settlement_mode',
        'advanceAmount' => 'number',
        'baseFee' => 'number',
        'discountedLimit' => 'number',
        'discountedQuantity' => 'number',
        'discountedUnitPrice' => 'number',
        'overLimitQuantity' => 'number',
        'overLimitUnitPrice' => 'number',
    ];

    /** camelCase API field => kind, for UtilityService contract fields. */
    public const SERVICE_FIELDS = [
        'name' => 'string',
        'propertyLabel' => 'string',
        'providerName' => 'string',
        'contractType' => 'string',
        'settlementMode' => 'settlement_mode',
        'tariffName' => 'string',
        'unit' => 'string',
        'currency' => 'string',
        'advanceAmount' => 'number',
        'baseFee' => 'number',
        'discountedLimit' => 'number',
        'discountedUnitPrice' => 'number',
        'overLimitUnitPrice' => 'number',
        'weatherLocationLabel' => 'string',
        'weatherLatitude' => 'latitude',
        'weatherLongitude' => 'longitude',
        'occupants' => 'integer',
    ];

    /** Validation rules for the extra bill fields (create + update). */
    public static function billValidationRules(bool $sometimes): array
    {
        $prefix = $sometimes ? 'sometimes|' : '';
        $rules = [
            'serviceId' => $prefix.'nullable|integer',
            'meterId' => $prefix.'nullable|integer',
            'documentExtractionId' => $prefix.'nullable|integer',
        ];
        foreach (self::BILL_FIELDS as $field => $kind) {
            $rules[$field] = $prefix.self::ruleFor($kind);
        }

        return $rules;
    }

    /** Validation rules for service create/update payloads. */
    public static function serviceValidationRules(bool $creating): array
    {
        $prefix = $creating ? '' : 'sometimes|';
        $rules = [
            'serviceType' => $prefix.($creating ? 'required|' : '').'in:'.implode(',', self::SERVICE_TYPES),
            'meterIds' => 'sometimes|nullable|array',
            'meterIds.*' => 'integer',
            'billIds' => 'sometimes|nullable|array',
            'billIds.*' => 'integer',
        ];
        foreach (self::SERVICE_FIELDS as $field => $kind) {
            $required = $creating && $field === 'name' ? 'required|' : 'nullable|';
            $rules[$field] = $prefix.$required.self::ruleFor($kind, false);
        }

        return $rules;
    }

    private static function ruleFor(string $kind, bool $nullable = true): string
    {
        $base = $nullable ? 'nullable|' : '';

        return $base.match ($kind) {
            'date' => 'date',
            'number' => 'numeric|min:0',
            'integer' => 'integer|min:0|max:100',
            'latitude' => 'numeric|between:-90,90',
            'longitude' => 'numeric|between:-180,180',
            'settlement_mode' => 'in:'.implode(',', self::SETTLEMENT_MODES),
            default => 'string|max:191',
        };
    }

    /**
     * Normalize extra bill fields from a resolved payload or an API
     * input array. Every known field is present in the result (null
     * when absent/invalid), so legacy bills read back with nulls.
     *
     * @return array<string, mixed>
     */
    public static function normalizeBillFields(array $source): array
    {
        $out = [];
        foreach (self::BILL_FIELDS as $field => $kind) {
            $out[$field] = self::normalizeValue($kind, $source[$field] ?? null);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function normalizeServiceFields(array $source): array
    {
        $out = [];
        foreach (self::SERVICE_FIELDS as $field => $kind) {
            $out[$field] = self::normalizeValue($kind, $source[$field] ?? null);
        }

        return $out;
    }

    public static function normalizeValue(string $kind, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($kind) {
            'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', substr($value, 0, 10))
                ? substr($value, 0, 10)
                : null,
            'number' => is_numeric($value) && (float) $value >= 0 ? round((float) $value, 4) : null,
            'integer' => is_numeric($value) ? max(0, min(100, (int) $value)) : null,
            // Coordinates are stored coarse (2 decimals, ~1 km) only.
            'latitude' => is_numeric($value) && abs((float) $value) <= 90
                ? round((float) $value, 2)
                : null,
            'longitude' => is_numeric($value) && abs((float) $value) <= 180
                ? round((float) $value, 2)
                : null,
            'settlement_mode' => in_array($value, self::SETTLEMENT_MODES, true) ? $value : null,
            default => is_string($value) && trim($value) !== ''
                ? mb_substr(trim($value), 0, 191)
                : null,
        };
    }

    public static function normalizeServiceType(mixed $value): ?string
    {
        return in_array($value, self::SERVICE_TYPES, true) ? $value : null;
    }

    /**
     * Service type for a legacy meter that predates the unified
     * utilities classification (stored serviceType is null and no
     * contract is linked). Without this the monthly weather rows
     * cannot tell gas from electricity, so the weather-adjusted gas
     * comparison and the electricity heat-day figures never appear.
     * Inference only fills a missing type; a stored or linked type
     * always wins, and an unrecognisable meter stays null.
     */
    public static function inferMeterServiceType(?string $name, ?string $unit, ?string $meterRole = null): ?string
    {
        $normalizedName = mb_strtolower(trim((string) $name));
        $normalizedUnit = mb_strtolower(trim((string) $unit));

        if (in_array($meterRole, ['export', 'production'], true)
            || str_contains($normalizedName, 'napelem')
            || str_contains($normalizedName, 'solar')) {
            return 'solar';
        }
        if (str_contains($normalizedName, 'gáz') || str_contains($normalizedName, 'gaz')) {
            return 'gas';
        }
        if (str_contains($normalizedName, 'villany')
            || str_contains($normalizedName, 'áram')
            || str_contains($normalizedName, 'aram')
            || $normalizedUnit === 'kwh') {
            return 'electricity';
        }
        if (str_contains($normalizedName, 'víz') || str_contains($normalizedName, 'viz')) {
            return 'water';
        }

        return null;
    }

    /**
     * Actual metered consumption only. An advance/partial bill's
     * quantity is an instalment basis, never a meter reading, even
     * when an older record stored it in consumptionQuantity.
     */
    public static function actualConsumptionQuantity(array $bill): ?float
    {
        if (($bill['settlementMode'] ?? null) === 'advance') {
            return null;
        }
        $value = $bill['consumptionQuantity'] ?? null;

        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }

    public static function normalizeMeterRole(mixed $value): ?string
    {
        return in_array($value, self::METER_ROLES, true) ? $value : null;
    }
}
