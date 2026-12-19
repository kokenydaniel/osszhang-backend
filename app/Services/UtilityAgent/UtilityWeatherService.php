<?php

namespace App\Services\UtilityAgent;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Open-Meteo weather for utility analysis (no API key). Only coarse
 * coordinates (2 decimals) are sent. Daily mean temperature and
 * sunshine duration are cached fresh for a few hours with a long-lived
 * stale copy, so an outage degrades to flagged stale data or
 * "unavailable" instead of breaking the overview.
 *
 * Heating degree days: HDD(day) = max(0, 18 - mean temperature °C).
 */
class UtilityWeatherService
{
    /**
     * Weather summary for a month vs the same month a year earlier.
     *
     * @return array{status:string, source:?string, checkedAt:?string, locationLabel:?string,
     *               heatingDegreeDays:?float, previousHeatingDegreeDays:?float,
     *               weatherAdjustedChangePercent:?float, sunshineHours:?float,
     *               previousSunshineHours:?float, note:string}
     */
    public function monthSummary(
        ?float $latitude,
        ?float $longitude,
        ?string $locationLabel,
        string $month,
        ?float $consumption = null,
        ?float $previousConsumption = null,
    ): array {
        $base = [
            'status' => 'missing_location',
            'source' => null,
            'checkedAt' => null,
            'locationLabel' => $locationLabel,
            'heatingDegreeDays' => null,
            'previousHeatingDegreeDays' => null,
            'weatherAdjustedChangePercent' => null,
            'sunshineHours' => null,
            'previousSunshineHours' => null,
            'note' => 'Nincs megadva település vagy durva koordináta az időjárás-összehasonlításhoz.',
        ];
        if ($latitude === null || $longitude === null) {
            return $base;
        }

        $lat = round($latitude, 2);
        $lon = round($longitude, 2);
        $start = CarbonImmutable::createFromFormat('!Y-m', $month)->startOfMonth();
        $end = $start->endOfMonth();
        $today = CarbonImmutable::today('Europe/Budapest');
        if ($end->greaterThan($today)) {
            $end = $today;
        }
        $prevStart = $start->subYear();
        $prevEnd = $prevStart->endOfMonth();

        $current = $this->daily($lat, $lon, $start, $end);
        $previous = $this->daily($lat, $lon, $prevStart, $prevEnd);

        if ($current === null && $previous === null) {
            return [...$base,
                'status' => 'unavailable',
                'source' => (string) config('utility_agent.weather.source_name', 'Open-Meteo'),
                'note' => 'Az időjárási adatforrás most nem elérhető.',
            ];
        }

        $stale = ($current['stale'] ?? false) || ($previous['stale'] ?? false);
        $hdd = $current !== null ? self::heatingDegreeDays($current['meanTemperatures']) : null;
        $prevHdd = $previous !== null ? self::heatingDegreeDays($previous['meanTemperatures']) : null;

        $adjusted = null;
        if ($consumption !== null && $previousConsumption !== null
            && $hdd !== null && $prevHdd !== null && $hdd > 0 && $prevHdd > 0
            && $previousConsumption > 0) {
            // Consumption per heating degree day, this year vs last year.
            $adjusted = round((($consumption / $hdd) / ($previousConsumption / $prevHdd) - 1) * 100, 1);
        }

        return [
            'status' => $stale ? 'stale' : 'ok',
            'source' => (string) config('utility_agent.weather.source_name', 'Open-Meteo'),
            'checkedAt' => $current['checkedAt'] ?? $previous['checkedAt'] ?? null,
            'locationLabel' => $locationLabel,
            'heatingDegreeDays' => $hdd,
            'previousHeatingDegreeDays' => $prevHdd,
            'weatherAdjustedChangePercent' => $adjusted,
            'sunshineHours' => $current !== null ? self::sunshineHours($current['sunshineSeconds']) : null,
            'previousSunshineHours' => $previous !== null ? self::sunshineHours($previous['sunshineSeconds']) : null,
            'note' => 'Fűtési foknap = Σ max(0, 18 − napi középhőmérséklet °C). '
                .($stale ? 'A forrás kiesése miatt korábbi, eltárolt adat látszik. ' : '')
                .'Durva koordinátára számolva, tájékoztató jellegű.',
        ];
    }

    /** @param array<int, float|null> $meanTemperatures */
    public static function heatingDegreeDays(array $meanTemperatures, ?float $base = null): float
    {
        $base ??= (float) config('utility_agent.weather.heating_base_celsius', 18.0);
        $sum = 0.0;
        foreach ($meanTemperatures as $temperature) {
            if (is_numeric($temperature)) {
                $sum += max(0.0, $base - (float) $temperature);
            }
        }

        return round($sum, 1);
    }

    /** @param array<int, float|null> $sunshineSeconds */
    public static function sunshineHours(array $sunshineSeconds): ?float
    {
        $values = array_filter($sunshineSeconds, fn ($v) => is_numeric($v));
        if ($values === []) {
            return null;
        }

        return round(array_sum($values) / 3600, 1);
    }

    /**
     * Daily series for a range, fresh-cached with a stale fallback.
     * Ranges ending more than 5 days ago use the archive (ERA5) API;
     * recent/current ranges use the forecast API with explicit dates.
     *
     * @return array{meanTemperatures: array, sunshineSeconds: array, checkedAt: string, stale: bool}|null
     */
    public function daily(float $lat, float $lon, CarbonImmutable $start, CarbonImmutable $end): ?array
    {
        $key = sprintf('utility-weather:%s:%s:%s:%s', $lat, $lon, $start->format('Y-m-d'), $end->format('Y-m-d'));
        $fresh = Cache::get($key.':fresh');
        if (is_array($fresh)) {
            return [...$fresh, 'stale' => false];
        }

        try {
            $result = $this->fetch($lat, $lon, $start, $end);
        } catch (\Throwable) {
            $stale = Cache::get($key.':stale');

            return is_array($stale) ? [...$stale, 'stale' => true] : null;
        }

        Cache::put($key.':fresh', $result, now()->addHours(
            max(1, (int) config('utility_agent.weather.fresh_ttl_hours', 6))
        ));
        Cache::put($key.':stale', $result, now()->addDays(
            max(1, (int) config('utility_agent.weather.stale_ttl_days', 30))
        ));

        return [...$result, 'stale' => false];
    }

    private function fetch(float $lat, float $lon, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $archive = $end->lessThan(CarbonImmutable::today('Europe/Budapest')->subDays(5));
        $url = (string) config(
            $archive ? 'utility_agent.weather.archive_url' : 'utility_agent.weather.forecast_url'
        );

        $response = Http::timeout(8)
            ->retry(1, 200, throw: false)
            ->withHeaders(['User-Agent' => 'Osszhang/1.0 (utility weather; Open-Meteo)'])
            ->get($url, [
                'latitude' => $lat,
                'longitude' => $lon,
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $end->format('Y-m-d'),
                'daily' => 'temperature_2m_mean,sunshine_duration',
                'timezone' => 'Europe/Budapest',
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Open-Meteo request failed with HTTP '.$response->status().'.');
        }

        $daily = $response->json('daily');
        $temperatures = is_array($daily['temperature_2m_mean'] ?? null) ? $daily['temperature_2m_mean'] : [];
        $sunshine = is_array($daily['sunshine_duration'] ?? null) ? $daily['sunshine_duration'] : [];
        if ($temperatures === [] || ! collect($temperatures)->contains(fn ($v) => is_numeric($v))) {
            throw new \RuntimeException('Open-Meteo response contained no daily temperatures.');
        }

        return [
            'meanTemperatures' => array_values($temperatures),
            'sunshineSeconds' => array_values($sunshine),
            'checkedAt' => CarbonImmutable::now('Europe/Budapest')->toIso8601String(),
        ];
    }
}
