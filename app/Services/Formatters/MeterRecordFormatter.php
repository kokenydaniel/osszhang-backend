<?php

namespace App\Services\Formatters;

use App\Models\Household;
use App\Models\Meter;
use App\Models\MeterReading;
use App\Models\UtilityServiceRecord;
use App\Support\UtilityAgentFields;

class MeterRecordFormatter extends AbstractEncryptedRecordFormatter
{
    /** @var array<int, ?string> linked contract id => service type */
    private array $linkedServiceTypes = [];

    public function meterLegacy(Meter $m): array
    {
        return [
            'name' => (string) $m->name,
            'location' => (string) $m->location,
        ];
    }

    public function meterResolved(Meter $m, Household $household): array
    {
        $resolved = $this->resolve($household, $m->encrypted_payload, $this->meterLegacy($m));
        // Unified utilities link classification; legacy meters read null.
        $resolved['serviceType'] = UtilityAgentFields::normalizeServiceType($resolved['serviceType'] ?? null);
        $resolved['meterRole'] = UtilityAgentFields::normalizeMeterRole($resolved['meterRole'] ?? null);
        $resolved['weatherLocationLabel'] = UtilityAgentFields::normalizeValue('string', $resolved['weatherLocationLabel'] ?? null);
        $resolved['weatherLatitude'] = UtilityAgentFields::normalizeValue('latitude', $resolved['weatherLatitude'] ?? null);
        $resolved['weatherLongitude'] = UtilityAgentFields::normalizeValue('longitude', $resolved['weatherLongitude'] ?? null);

        return $resolved;
    }

    public function persistMeter(Meter $m, Household $household, array $sensitive): void
    {
        $sensitive['serviceType'] = UtilityAgentFields::normalizeServiceType($sensitive['serviceType'] ?? null);
        $sensitive['meterRole'] = UtilityAgentFields::normalizeMeterRole($sensitive['meterRole'] ?? null);
        $sensitive['weatherLocationLabel'] = UtilityAgentFields::normalizeValue('string', $sensitive['weatherLocationLabel'] ?? null);
        $sensitive['weatherLatitude'] = UtilityAgentFields::normalizeValue('latitude', $sensitive['weatherLatitude'] ?? null);
        $sensitive['weatherLongitude'] = UtilityAgentFields::normalizeValue('longitude', $sensitive['weatherLongitude'] ?? null);
        $this->persist($household, $m, $sensitive, [
            'name' => '—',
            'location' => '—',
        ]);
    }

    public function readingLegacy(MeterReading $r): array
    {
        return [
            'value' => (float) $r->value,
            'consumption' => (float) $r->consumption,
        ];
    }

    public function readingResolved(MeterReading $r, Household $household): array
    {
        return $this->resolve($household, $r->encrypted_payload, $this->readingLegacy($r));
    }

    public function persistReading(MeterReading $r, Household $household, array $sensitive): void
    {
        $this->persist($household, $r, $sensitive, [
            'value' => 0,
            'consumption' => 0,
        ]);
    }

    public function formatMeter(Meter $m, Household $household): array
    {
        $s = $this->meterResolved($m, $household);
        $readings = $m->relationLoaded('readings')
            ? $m->readings->map(fn (MeterReading $r) => $this->formatReading($r, $household))->values()->all()
            : [];

        return [
            'id' => $m->id,
            'name' => (string) ($s['name'] ?? ''),
            'unit' => $m->unit,
            'location' => (string) ($s['location'] ?? ''),
            'icon' => $m->icon,
            'serviceId' => isset($m->utility_service_id) ? (int) $m->utility_service_id : null,
            'serviceType' => $this->resolvedServiceType($m, $household, $s),
            'meterRole' => $s['meterRole'] ?? null,
            'weatherLocationLabel' => $s['weatherLocationLabel'] ?? null,
            'weatherLatitude' => $s['weatherLatitude'] ?? null,
            'weatherLongitude' => $s['weatherLongitude'] ?? null,
            'readings' => $readings,
        ];
    }

    /**
     * Stored type first, then the linked contract's type, then a
     * legacy inference from name/unit. Legacy meters carry no stored
     * type, and without a resolved type the monthly weather rows
     * cannot show the gas weather correction or electricity heat
     * days. Read-only: nothing is written back to the record.
     *
     * @param  array<string, mixed>  $resolved
     */
    private function resolvedServiceType(Meter $m, Household $household, array $resolved): ?string
    {
        $stored = UtilityAgentFields::normalizeServiceType($resolved['serviceType'] ?? null);
        if ($stored !== null) {
            return $stored;
        }

        if ($m->utility_service_id !== null) {
            $serviceId = (int) $m->utility_service_id;
            if (! array_key_exists($serviceId, $this->linkedServiceTypes)) {
                $linked = UtilityServiceRecord::query()
                    ->where('household_id', $household->id)
                    ->whereKey($serviceId)
                    ->value('service_type');
                $this->linkedServiceTypes[$serviceId] = UtilityAgentFields::normalizeServiceType($linked);
            }
            if ($this->linkedServiceTypes[$serviceId] !== null) {
                return $this->linkedServiceTypes[$serviceId];
            }
        }

        return UtilityAgentFields::inferMeterServiceType(
            isset($resolved['name']) ? (string) $resolved['name'] : null,
            $m->unit !== null ? (string) $m->unit : null,
            UtilityAgentFields::normalizeMeterRole($resolved['meterRole'] ?? null),
        );
    }

    public function formatReading(MeterReading $r, Household $household): array
    {
        $s = $this->readingResolved($r, $household);

        return [
            'id' => $r->id,
            'meter_id' => $r->meter_id,
            'value' => (float) ($s['value'] ?? 0),
            'consumption' => (float) ($s['consumption'] ?? 0),
            'date' => $r->date,
            'month' => $r->month,
            'year' => $r->year,
            'is_reset' => (bool) $r->is_reset,
            'is_estimated' => (bool) $r->is_estimated,
            'is_official' => (bool) $r->is_official,
        ];
    }
}
