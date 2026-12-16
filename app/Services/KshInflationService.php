<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Latest Hungarian consumer-price inflation from the KSH (HCSO) STADAT
 * table 1.2.1.2 CSV download. The table is monthly, so a fresh value is
 * cached until the next monthly release window; a long-lived stale copy
 * is kept so a KSH outage degrades to "last known value" (flagged as
 * stale) instead of breaking the savings page. The frontend always
 * allows a manual override on top of this value.
 *
 * Source credit (CC BY 4.0): KSH / ksh.hu — the API response carries the
 * source name and table URL so the UI can show them next to the number.
 */
class KshInflationService
{
    public const SOURCE_URL = 'https://www.ksh.hu/stadat_files/ara/en/ara0040.csv';

    public const TABLE_URL = 'https://www.ksh.hu/stadat_files/ara/hu/ara0040.html';

    private const FRESH_KEY = 'ksh.inflation.fresh';

    private const STALE_KEY = 'ksh.inflation.stale';

    private const MONTHS = [
        'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4,
        'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8,
        'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
        'január' => 1, 'február' => 2, 'március' => 3, 'április' => 4,
        'május' => 5, 'június' => 6, 'július' => 7, 'augusztus' => 8,
        'szeptember' => 9, 'október' => 10, 'november' => 11, 'december' => 12,
    ];

    /**
     * @return array{period: string, year_over_year_percent: float, month_over_month_percent: float|null, source: string, source_url: string, fetched_at: string, stale: bool}
     *
     * @throws RuntimeException when KSH is unreachable and no cached copy exists
     */
    public function latest(): array
    {
        $fresh = Cache::get(self::FRESH_KEY);
        if (is_array($fresh)) {
            return $fresh;
        }

        try {
            $parsed = $this->fetchAndParse();
        } catch (\Throwable $e) {
            $stale = Cache::get(self::STALE_KEY);
            if (is_array($stale)) {
                return [...$stale, 'stale' => true];
            }
            throw new RuntimeException('KSH inflation data is unavailable.', 0, $e);
        }

        $result = [
            ...$parsed,
            'source' => 'KSH STADAT 1.2.1.2',
            'source_url' => self::TABLE_URL,
            'fetched_at' => CarbonImmutable::now('Europe/Budapest')->toIso8601String(),
            'stale' => false,
        ];

        Cache::put(self::FRESH_KEY, $result, $this->freshTtl($parsed['period']));
        Cache::put(self::STALE_KEY, $result, now()->addDays(90));

        return $result;
    }

    /**
     * Monthly data: when the value already covers last month, keep it
     * until the next release window (9th of next month, morning). When
     * the release is late (older period), re-check within half a day.
     */
    private function freshTtl(string $period): CarbonImmutable
    {
        $now = CarbonImmutable::now('Europe/Budapest');
        $lastMonth = $now->startOfMonth()->subMonth()->format('Y-m');
        if ($period >= $lastMonth) {
            return $now->startOfMonth()->addMonth()->setDay(9)->setTime(9, 0);
        }

        return $now->addHours(12);
    }

    /**
     * @return array{period: string, year_over_year_percent: float, month_over_month_percent: float|null}
     */
    private function fetchAndParse(): array
    {
        $response = Http::timeout(8)
            ->retry(2, 200, throw: false)
            ->withHeaders(['User-Agent' => 'Osszhang/1.0 (household finance; KSH STADAT monthly)'])
            ->get(self::SOURCE_URL);

        if (! $response->successful()) {
            throw new RuntimeException('KSH STADAT download failed with HTTP '.$response->status().'.');
        }

        return self::parseCsv($response->body());
    }

    /**
     * Parse the STADAT CSV: two stacked sections (previous year = 100,
     * then previous month = 100), one row per month, headline index in
     * the "Total" / "Összesen" column. Public and static for tests.
     *
     * @return array{period: string, year_over_year_percent: float, month_over_month_percent: float|null}
     */
    public static function parseCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $lines = preg_split('/\r\n|\r|\n/', $csv) ?: [];
        $delimiter = str_contains($lines[0] ?? '', ';') ? ';' : ',';

        $totalColumn = null;
        $section = null;
        $year = null;
        $yearOverYear = [];
        $monthOverMonth = [];

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map(
                static fn ($cell) => trim((string) $cell),
                str_getcsv($line, $delimiter),
            );
            $joined = mb_strtolower(implode(' ', $cells));

            if ($totalColumn === null) {
                foreach ($cells as $index => $cell) {
                    $name = mb_strtolower($cell);
                    if ($name === 'total' || $name === 'összesen') {
                        $totalColumn = $index;
                        break;
                    }
                }
                if ($totalColumn !== null) {
                    continue;
                }
            }

            // Stacked sections: only the first two are wanted (previous
            // year = 100, previous month = 100). Later sections
            // (December of previous year, year-to-date cumulated) must
            // not overwrite the monthly rows above them.
            if (str_starts_with($joined, 'corresponding period of the previous year')
                || str_starts_with($joined, 'előző év azonos')) {
                $section = 'yoy';
                $year = null;
                continue;
            }
            if (str_starts_with($joined, 'previous month = 100')
                || str_starts_with($joined, 'előző hónap = 100')) {
                $section = 'mom';
                $year = null;
                continue;
            }
            if (str_contains($joined, '= 100')) {
                $section = null;
                $year = null;
                continue;
            }
            if ($section === null || $totalColumn === null) {
                continue;
            }

            if (preg_match('/^(20\d{2})$/', $cells[0] ?? '', $match)) {
                $year = (int) $match[1];
            }
            $month = self::MONTHS[mb_strtolower($cells[1] ?? '')] ?? null;
            if ($year === null || $month === null) {
                continue;
            }
            $index = self::parseIndex($cells[$totalColumn] ?? '');
            if ($index === null) {
                continue;
            }
            $period = sprintf('%04d-%02d', $year, $month);
            if ($section === 'yoy') {
                $yearOverYear[$period] = $index - 100.0;
            } else {
                $monthOverMonth[$period] = $index - 100.0;
            }
        }

        if ($yearOverYear === []) {
            throw new RuntimeException('KSH STADAT CSV contained no headline CPI rows.');
        }

        ksort($yearOverYear);
        $period = array_key_last($yearOverYear);
        $currentPeriod = CarbonImmutable::now('Europe/Budapest')->format('Y-m');
        if ($period > $currentPeriod) {
            throw new RuntimeException('KSH STADAT CSV contained a future period.');
        }

        return [
            'period' => $period,
            'year_over_year_percent' => round($yearOverYear[$period], 1),
            'month_over_month_percent' => isset($monthOverMonth[$period])
                ? round($monthOverMonth[$period], 1)
                : null,
        ];
    }

    private static function parseIndex(string $value): ?float
    {
        $normalized = str_replace([' ', "\u{00A0}"], '', $value);
        $normalized = str_replace(',', '.', $normalized);
        if (! is_numeric($normalized)) {
            return null;
        }
        $index = (float) $normalized;

        // A headline CPI index outside this band means the table layout
        // changed under us; refuse rather than show a wrong number.
        return $index >= 50.0 && $index <= 200.0 ? $index : null;
    }
}
