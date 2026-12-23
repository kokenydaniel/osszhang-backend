<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Meter;
use App\Models\User;
use App\Services\MeterService;
use App\Services\UtilityAgent\UtilityServiceManager;
use App\Services\UtilityAgent\UtilityWeatherService;
use App\Support\HouseholdRole;
use App\Support\UtilityAgentFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Monthly local weather beside calendar-month meter consumption.
 *
 * Weather location belongs to a property/contract, never to a national
 * average. Coordinates are rounded to two decimals before storage or
 * any Open-Meteo request. Partial participants do not use Közműórák
 * and must not gain property/contract weather data through this API.
 */
class UtilityWeatherController extends Controller
{
    public function monthly(
        Request $request,
        Meter $meter,
        MeterService $meters,
        UtilityServiceManager $services,
        UtilityWeatherService $weather,
    ): JsonResponse {
        $user = $this->user($request);
        $this->ensureHousehold($user, $meter);
        $this->ensureNotPartial($user);

        $validated = $request->validate([
            'year' => 'sometimes|integer|between:2000,2100',
        ]);
        $year = (int) ($validated['year'] ?? now('Europe/Budapest')->year);
        $household = $user->household;
        $resolved = collect($meters->listForHousehold($household))->firstWhere('id', (int) $meter->id) ?? [];
        $propertyLabel = $this->label($resolved['location'] ?? null);
        $location = $this->resolveLocation($user, $meter, $resolved, $propertyLabel, $meters, $services);

        $summary = $weather->monthlySummaries(
            $location['latitude'],
            $location['longitude'],
            $location['label'],
            $year,
        );

        return response()->json([
            'data' => [
                ...$summary,
                'propertyLabel' => $propertyLabel,
                'locationConfigured' => $location['latitude'] !== null && $location['longitude'] !== null,
                'locationAmbiguous' => $location['ambiguous'],
            ],
        ]);
    }

    public function locations(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $this->ensureNotPartial($user);
        $validated = $request->validate([
            'q' => 'required|string|min:2|max:100',
        ]);
        $query = trim((string) $validated['q']);
        $cacheKey = 'utility-weather-locations:'.sha1(mb_strtolower($query));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['data' => $cached]);
        }

        try {
            $response = Http::timeout(8)->acceptJson()->get(
                (string) config('utility_agent.weather.geocoding_url', 'https://geocoding-api.open-meteo.com/v1/search'),
                [
                    'name' => $query,
                    'count' => 8,
                    'language' => 'hu',
                    'format' => 'json',
                ],
            );
            if (! $response->successful()) {
                return response()->json(['data' => [], 'message' => 'A településkeresés most nem elérhető.']);
            }
            $results = [];
            foreach (($response->json('results') ?? []) as $row) {
                if (! is_array($row) || ! isset($row['latitude'], $row['longitude'], $row['name'])) {
                    continue;
                }
                $parts = array_filter([
                    (string) $row['name'],
                    isset($row['admin1']) ? (string) $row['admin1'] : null,
                    isset($row['country']) ? (string) $row['country'] : null,
                ]);
                $results[] = [
                    'label' => implode(', ', array_unique($parts)),
                    'latitude' => round((float) $row['latitude'], 2),
                    'longitude' => round((float) $row['longitude'], 2),
                ];
            }
            Cache::put($cacheKey, $results, now()->addDays(30));

            return response()->json(['data' => $results]);
        } catch (\Throwable) {
            return response()->json(['data' => [], 'message' => 'A településkeresés most nem elérhető.']);
        }
    }

    public function updateLocation(
        Request $request,
        MeterService $meters,
        UtilityServiceManager $services,
    ): JsonResponse {
        $user = $this->user($request);
        HouseholdRole::ensureCanEdit($user);
        $this->ensureNotPartial($user);

        $validated = $request->validate([
            'propertyLabel' => 'required|string|max:191',
            'weatherLocationLabel' => 'nullable|string|max:191',
            'weatherLatitude' => 'nullable|numeric|between:-90,90',
            'weatherLongitude' => 'nullable|numeric|between:-180,180',
        ]);
        $propertyLabel = trim((string) $validated['propertyLabel']);
        $latitude = UtilityAgentFields::normalizeValue('latitude', $validated['weatherLatitude'] ?? null);
        $longitude = UtilityAgentFields::normalizeValue('longitude', $validated['weatherLongitude'] ?? null);
        if (($latitude === null) !== ($longitude === null)) {
            throw ValidationException::withMessages([
                'weatherLatitude' => 'A helyhez mindkét koordináta szükséges.',
            ]);
        }
        $label = UtilityAgentFields::normalizeValue('string', $validated['weatherLocationLabel'] ?? null);
        if ($latitude === null) {
            $label = null;
        } elseif ($label === null) {
            $label = 'Beállított hely';
        }

        $household = $user->household;
        $updatedMeters = 0;
        foreach ($meters->listForHousehold($household) as $resolved) {
            if ($this->label($resolved['location'] ?? null) !== $propertyLabel) {
                continue;
            }
            $meters->update($household, (int) $resolved['id'], [
                'weatherLocationLabel' => $label,
                'weatherLatitude' => $latitude,
                'weatherLongitude' => $longitude,
            ]);
            $updatedMeters++;
        }

        $updatedServices = 0;
        foreach ($services->listForHousehold($household, $user) as $service) {
            if ($this->label($service['propertyLabel'] ?? null) !== $propertyLabel) {
                continue;
            }
            $services->update($household, (int) $service['id'], [
                'weatherLocationLabel' => $label,
                'weatherLatitude' => $latitude,
                'weatherLongitude' => $longitude,
            ]);
            $updatedServices++;
        }

        if ($updatedMeters === 0 && $updatedServices === 0) {
            throw ValidationException::withMessages([
                'propertyLabel' => 'Ehhez az ingatlanhoz nem tartozik óra vagy szerződés.',
            ]);
        }

        return response()->json([
            'data' => [
                'propertyLabel' => $propertyLabel,
                'weatherLocationLabel' => $label,
                'weatherLatitude' => $latitude,
                'weatherLongitude' => $longitude,
                'updatedMeters' => $updatedMeters,
                'updatedServices' => $updatedServices,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @return array{label:?string, latitude:?float, longitude:?float, ambiguous:bool}
     */
    private function resolveLocation(
        User $user,
        Meter $meter,
        array $resolved,
        ?string $propertyLabel,
        MeterService $meters,
        UtilityServiceManager $services,
    ): array {
        $own = $this->locationFrom($resolved);
        if ($own !== null) {
            return [...$own, 'ambiguous' => false];
        }

        $household = $user->household;
        $serviceRows = $services->listForHousehold($household, $user);
        if ($meter->utility_service_id !== null) {
            foreach ($serviceRows as $service) {
                if ((int) $service['id'] === (int) $meter->utility_service_id) {
                    $linked = $this->locationFrom($service);
                    if ($linked !== null) {
                        return [...$linked, 'ambiguous' => false];
                    }
                }
            }
        }

        if ($propertyLabel === null) {
            return ['label' => null, 'latitude' => null, 'longitude' => null, 'ambiguous' => false];
        }

        $candidates = [];
        foreach ($meters->listForHousehold($household) as $otherResolved) {
            if ($this->label($otherResolved['location'] ?? null) !== $propertyLabel) {
                continue;
            }
            $candidate = $this->locationFrom($otherResolved);
            if ($candidate !== null) {
                $candidates[$candidate['latitude'].','.$candidate['longitude']] = $candidate;
            }
        }
        foreach ($serviceRows as $service) {
            if ($this->label($service['propertyLabel'] ?? null) !== $propertyLabel) {
                continue;
            }
            $candidate = $this->locationFrom($service);
            if ($candidate !== null) {
                $candidates[$candidate['latitude'].','.$candidate['longitude']] = $candidate;
            }
        }

        if (count($candidates) === 1) {
            return [...array_values($candidates)[0], 'ambiguous' => false];
        }

        return [
            'label' => null,
            'latitude' => null,
            'longitude' => null,
            'ambiguous' => count($candidates) > 1,
        ];
    }

    /** @param array<string, mixed> $row */
    private function locationFrom(array $row): ?array
    {
        $latitude = UtilityAgentFields::normalizeValue('latitude', $row['weatherLatitude'] ?? null);
        $longitude = UtilityAgentFields::normalizeValue('longitude', $row['weatherLongitude'] ?? null);
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return [
            'label' => UtilityAgentFields::normalizeValue('string', $row['weatherLocationLabel'] ?? null) ?? 'Beállított hely',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    private function label(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $label = trim($value);

        return $label === '' ? null : $label;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function ensureHousehold(User $user, Meter $meter): void
    {
        if ((int) $meter->household_id !== (int) $user->household_id) {
            abort(404);
        }
    }

    private function ensureNotPartial(User $user): void
    {
        if ($user->role === HouseholdRole::PARTIAL) {
            abort(403, 'Ehhez a nézethez nincs jogosultság.');
        }
    }
}
