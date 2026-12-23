<?php

namespace App\Services\UtilityAgent;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Open-Meteo weather for utility analysis (no API key). Only coarse
 * coordinates (2 decimals) are sent. Daily mean/maximum temperature and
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
     * @return array<string, mixed>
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
            'meanTemperature' => null,
            'previousMeanTemperature' => null,
            'maxTemperature' => null,
            'previousMaxTemperature' => null,
            'heatDays' => null,
            'previousHeatDays' => null,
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
        $currentSummary = $current !== null ? self::summarizeDaily($current) : null;
        $previousSummary = $previous !== null ? self::summarizeDaily($previous) : null;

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
            'meanTemperature' => $currentSummary['meanTemperature'] ?? null,
            'previousMeanTemperature' => $previousSummary['meanTemperature'] ?? null,
            'maxTemperature' => $currentSummary['maxTemperature'] ?? null,
            'previousMaxTemperature' => $previousSummary['maxTemperature'] ?? null,
            'heatDays' => $currentSummary['heatDays'] ?? null,
            'previousHeatDays' => $previousSummary['heatDays'] ?? null,
            'note' => 'Fűtési foknap = Σ max(0, 18 − napi középhőmérséklet °C). '
                .($stale ? 'A forrás kiesése miatt korábbi, eltárolt adat látszik. ' : '')
                .'Durva koordinátára számolva, tájékoztató jellegű.',
        ];
    }

    /**
     * Monthly weather for a calendar year and the same months a year
     * earlier. One archive range plus one recent range (when needed)
     * keeps this to at most two Open-Meteo calls before caching.
     *
     * @return array{status:string, source:?string, checkedAt:?string,
     *               locationLabel:?string, year:int, months:array<int, array<string, mixed>>, note:string}
     */
    public function monthlySummaries(
        ?float $latitude,
        ?float $longitude,
        ?string $locationLabel,
        int $year,
    ): array {
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[] = ['month' => $month, 'current' => null, 'previous' => null];
        }
        $base = [
            'status' => 'missing_location',
            'source' => null,
            'checkedAt' => null,
            'locationLabel' => $locationLabel,
            'year' => $year,
            'months' => $months,
            'note' => 'Nincs beállítva időjárási hely ehhez az ingatlanhoz.',
        ];
        if ($latitude === null || $longitude === null) {
            return $base;
        }

        $lat = round($latitude, 2);
        $lon = round($longitude, 2);
        $today = CarbonImmutable::today('Europe/Budapest');
        $start = CarbonImmutable::create($year - 1, 1, 1, 0, 0, 0, 'Europe/Budapest');
        $end = CarbonImmutable::create($year, 12, 31, 0, 0, 0, 'Europe/Budapest');
        if ($end->greaterThan($today)) {
            $end = $today;
        }
        if ($end->lessThan($start)) {
            return [...$base, 'status' => 'unavailable', 'source' => (string) config('utility_agent.weather.source_name', 'Open-Meteo'),
                'note' => 'Ehhez az évhez még nincs időjárási adat.'];
        }

        $archiveEnd = $today->subDays(6);
        $ranges = [];
        if ($start->lessThanOrEqualTo($archiveEnd)) {
            $ranges[] = [$start, $end->lessThan($archiveEnd) ? $end : $archiveEnd];
        }
        if ($end->greaterThan($archiveEnd)) {
            $recentStart = $start->greaterThan($archiveEnd->addDay()) ? $start : $archiveEnd->addDay();
            $ranges[] = [$recentStart, $end];
        }

        $dailyRows = [];
        $checkedAt = null;
        $stale = false;
        $anyData = false;
        foreach ($ranges as [$rangeStart, $rangeEnd]) {
            $daily = $this->daily($lat, $lon, $rangeStart, $rangeEnd);
            if ($daily === null) {
                continue;
            }
            $anyData = true;
            $stale = $stale || ($daily['stale'] ?? false);
            $checkedAt = $daily['checkedAt'] ?? $checkedAt;
            foreach (($daily['dates'] ?? []) as $index => $date) {
                if (! is_string($date) || strlen($date) < 7) {
                    continue;
                }
                $dailyRows[] = [
                    'date' => $date,
                    'mean' => $daily['meanTemperatures'][$index] ?? null,
                    'max' => $daily['maxTemperatures'][$index] ?? null,
                ];
            }
        }

        if (! $anyData) {
            return [...$base, 'status' => 'unavailable',
                'source' => (string) config('utility_agent.weather.source_name', 'Open-Meteo'),
                'note' => 'Az időjárási adatforrás most nem elérhető.'];
        }

        $grouped = [];
        foreach ($dailyRows as $row) {
            $grouped[substr($row['date'], 0, 7)][] = $row;
        }
        foreach ($months as &$monthRow) {
            foreach (['current' => $year, 'previous' => $year - 1] as $key => $rowYear) {
                $monthKey = sprintf('%04d-%02d', $rowYear, $monthRow['month']);
                if (! isset($grouped[$monthKey])) {
                    continue;
                }
                $rows = $grouped[$monthKey];
                $monthStart = CarbonImmutable::create($rowYear, $monthRow['month'], 1, 0, 0, 0, 'Europe/Budapest');
                $summary = self::summarizeDaily([
                    'meanTemperatures' => array_column($rows, 'mean'),
                    'maxTemperatures' => array_column($rows, 'max'),
                ]);
                $summary['days'] = count($rows);
                $summary['daysInMonth'] = (int) $monthStart->daysInMonth;
                $summary['isPartial'] = count($rows) < (int) $monthStart->daysInMonth;
                $monthRow[$key] = $summary;
            }
        }
        unset($monthRow);

        return [
            'status' => $stale ? 'stale' : 'ok',
            'source' => (string) config('utility_agent.weather.source_name', 'Open-Meteo'),
            'checkedAt' => $checkedAt,
            'locationLabel' => $locationLabel,
            'year' => $year,
            'months' => $months,
            'note' => 'Helyi időjárás durva koordinátára számolva, tájékoztató jellegű.'
                .($stale ? ' A forrás kiesése miatt korábbi, eltárolt adat látszik.' : ''),
        ];
    }

    /**
     * @param  array{meanTemperatures?: array, maxTemperatures?: array}  $daily
     * @return array{meanTemperature:?float, maxTemperature:?float, heatDays:?int, heatingDegreeDays:?float}
     */
    public static function summarizeDaily(array $daily): array
    {
        $means = array_values(array_filter($daily['meanTemperatures'] ?? [], 'is_numeric'));
        $maxima = array_values(array_filter($daily['maxTemperatures'] ?? [], 'is_numeric'));

        return [
            'meanTemperature' => $means !== [] ? round(array_sum($means) / count($means), 1) : null,
            'maxTemperature' => $maxima !== [] ? round(max($maxima), 1) : null,
            'heatDays' => $maxima !== [] ? count(array_filter($maxima, fn ($value) => (float) $value >= 30.0)) : null,
            'heatingDegreeDays' => $means !== [] ? self::heatingDegreeDays($means) : null,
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
     * @return array{dates: array, meanTemperatures: array, maxTemperatures: array, sunshineSeconds: array, checkedAt: string, stale: bool}|null
     */
    public function daily(float $lat, float $lon, CarbonImmutable $start, CarbonImmutable $end): ?array
    {
        $key = sprintf('utility-weather:v2:%s:%s:%s:%s', $lat, $lon, $start->format('Y-m-d'), $end->format('Y-m-d'));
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
                'daily' => 'temperature_2m_mean,temperature_2m_max,sunshine_duration',
                'timezone' => 'Europe/Budapest',
            ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Open-Meteo request failed with HTTP '.$response->status().'.');
        }

        $daily = $response->json('daily');
        $dates = is_array($daily['time'] ?? null) ? $daily['time'] : [];
        $temperatures = is_array($daily['temperature_2m_mean'] ?? null) ? $daily['temperature_2m_mean'] : [];
        $maxima = is_array($daily['temperature_2m_max'] ?? null) ? $daily['temperature_2m_max'] : [];
        $sunshine = is_array($daily['sunshine_duration'] ?? null) ? $daily['sunshine_duration'] : [];
        if ($temperatures === [] || ! collect($temperatures)->contains(fn ($v) => is_numeric($v))) {
            throw new \RuntimeException('Open-Meteo response contained no daily temperatures.');
        }

        return [
            'dates' => array_values($dates),
            'meanTemperatures' => array_values($temperatures),
            'maxTemperatures' => array_values($maxima),
            'sunshineSeconds' => array_values($sunshine),
            'checkedAt' => CarbonImmutable::now('Europe/Budapest')->toIso8601String(),
        ];
    }
}
