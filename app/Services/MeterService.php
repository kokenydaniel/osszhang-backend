<?php

namespace App\Services;

use App\Models\Household;
use App\Models\Meter;
use App\Models\MeterReading;
use App\Models\Utility;
use App\Services\UtilityAgent\UtilityServiceManager;
use DateTime;
use Illuminate\Http\Request;

class MeterService
{
    public function __construct(
        private readonly EncryptedRecordService $crypto,
    ) {}

    private function recalculateConsumptions(int $meterId, Household $household): void
    {
        $readings = MeterReading::where('meter_id', $meterId)
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $previous = null;
        foreach ($readings as $reading) {
            $resolved = $this->crypto->readingResolved($reading, $household);
            $value = (float) ($resolved['value'] ?? 0);

            if (! $previous) {
                $consumption = 0;
            } elseif ($reading->is_reset) {
                $consumption = 0;
            } else {
                $prevValue = (float) ($this->crypto->readingResolved($previous, $household)['value'] ?? 0);
                $diff = $value - $prevValue;
                $consumption = $diff >= 0 ? $diff : $value;
            }

            $this->crypto->persistReading($reading, $household, [
                'value' => $value,
                'consumption' => $consumption,
            ]);
            $reading->save();

            $previous = $reading;
        }
    }

    public function listForHousehold(Household $household): array
    {
        return Meter::where('household_id', $household->id)
            ->with(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')])
            ->get()
            ->map(fn ($m) => $this->crypto->formatMeter($m, $household))
            ->all();
    }

    public function create(Household $household, array $validated): array
    {
        $meter = new Meter([
            'household_id' => $household->id,
            'unit' => $validated['unit'],
            'icon' => 'gauge',
            'utility_service_id' => app(UtilityServiceManager::class)
                ->validateServiceId($household, $validated['serviceId'] ?? null),
        ]);
        $this->crypto->persistMeter($meter, $household, [
            'name' => $validated['name'],
            'location' => $validated['location'] ?? 'Otthon',
            'serviceType' => $validated['serviceType'] ?? null,
            'meterRole' => $validated['meterRole'] ?? null,
            'weatherLocationLabel' => $validated['weatherLocationLabel'] ?? null,
            'weatherLatitude' => $validated['weatherLatitude'] ?? null,
            'weatherLongitude' => $validated['weatherLongitude'] ?? null,
        ]);
        $meter->save();

        return $this->crypto->formatMeter($meter->load('readings'), $household);
    }

    public function update(Household $household, int|string $id, array $validated): array
    {
        $meter = Meter::where('household_id', $household->id)->findOrFail($id);
        $resolved = $this->crypto->meterResolved($meter, $household);

        if (array_key_exists('unit', $validated) && $validated['unit'] !== null) {
            $meter->unit = $validated['unit'];
        }
        if (array_key_exists('serviceId', $validated)) {
            $meter->utility_service_id = app(UtilityServiceManager::class)
                ->validateServiceId($household, $validated['serviceId']);
        }
        foreach (['name', 'location', 'serviceType', 'meterRole', 'weatherLocationLabel', 'weatherLatitude', 'weatherLongitude'] as $field) {
            if (array_key_exists($field, $validated)) {
                $resolved[$field] = $validated[$field];
            }
        }
        $this->crypto->persistMeter($meter, $household, $resolved);
        $meter->save();

        return $this->crypto->formatMeter(
            $meter->fresh()->load(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')]),
            $household,
        );
    }

    public function show(Household $household, int|string $id): array
    {
        $meter = Meter::where('household_id', $household->id)
            ->with(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')])
            ->findOrFail($id);

        return $this->crypto->formatMeter($meter, $household);
    }

    public function addReading(Household $household, int|string $id, array $validated, Request $request): array
    {
        $meter = Meter::where('household_id', $household->id)->findOrFail($id);

        $date = new DateTime($validated['date']);

        $reading = new MeterReading([
            'meter_id' => $meter->id,
            'date' => $validated['date'],
            'month' => (int) $date->format('m'),
            'year' => (int) $date->format('Y'),
            'is_reset' => $request->boolean('isReset') || $request->boolean('is_reset'),
            'is_estimated' => $request->boolean('isEstimated') || $request->boolean('is_estimated'),
            'is_official' => $request->boolean('isOfficial') || $request->boolean('is_official'),
        ]);
        $this->crypto->persistReading($reading, $household, [
            'value' => (float) $validated['value'],
            'consumption' => 0,
        ]);
        $reading->save();

        $this->recalculateConsumptions($meter->id, $household);

        return $this->crypto->formatMeter(
            $meter->fresh()->load(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')]),
            $household,
        );
    }

    public function updateReading(Household $household, int|string $meterId, int|string $readingId, array $validated, Request $request): array
    {
        $meter = Meter::where('household_id', $household->id)->findOrFail($meterId);
        $reading = MeterReading::where('meter_id', $meter->id)->findOrFail($readingId);

        $date = new DateTime($validated['date']);
        $reading->date = $validated['date'];
        $reading->month = (int) $date->format('m');
        $reading->year = (int) $date->format('Y');
        if ($request->has('isReset') || $request->has('is_reset')) {
            $reading->is_reset = $request->boolean('isReset') || $request->boolean('is_reset');
        }
        if ($request->has('isEstimated') || $request->has('is_estimated')) {
            $reading->is_estimated = $request->boolean('isEstimated') || $request->boolean('is_estimated');
        }
        if ($request->has('isOfficial') || $request->has('is_official')) {
            $reading->is_official = $request->boolean('isOfficial') || $request->boolean('is_official');
        }
        $resolved = $this->crypto->readingResolved($reading, $household);
        $resolved['value'] = (float) $validated['value'];
        $this->crypto->persistReading($reading, $household, $resolved);
        $reading->save();

        $this->recalculateConsumptions($meter->id, $household);

        return $this->crypto->formatMeter(
            $meter->fresh()->load(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')]),
            $household,
        );
    }

    public function deleteReading(Household $household, int|string $meterId, int|string $readingId): array
    {
        $meter = Meter::where('household_id', $household->id)->findOrFail($meterId);
        MeterReading::where('meter_id', $meter->id)->findOrFail($readingId)->delete();

        $this->recalculateConsumptions($meter->id, $household);

        return $this->crypto->formatMeter(
            $meter->fresh()->load(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')]),
            $household,
        );
    }

    public function deleteReadingsBulk(Household $household, int|string $meterId, array $readingIds): array
    {
        $meter = Meter::where('household_id', $household->id)->findOrFail($meterId);
        MeterReading::where('meter_id', $meter->id)->whereIn('id', $readingIds)->delete();

        $this->recalculateConsumptions($meter->id, $household);

        return $this->crypto->formatMeter(
            $meter->fresh()->load(['readings' => fn ($q) => $q->orderBy('date', 'desc')->orderBy('created_at', 'desc')->orderBy('id', 'desc')]),
            $household,
        );
    }

    public function delete(int $householdId, int|string $id): void
    {
        $meter = Meter::where('household_id', $householdId)->findOrFail($id);
        Utility::query()->where('household_id', $householdId)
            ->where('meter_id', $meter->id)
            ->update(['meter_id' => null]);
        $meter->delete();
    }
}
