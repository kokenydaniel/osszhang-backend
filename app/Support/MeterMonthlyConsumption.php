<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Allocates cumulative meter-reading differences to calendar months.
 *
 * Only actual readings (own or official) are anchors and determine the exact
 * total between endpoints. Estimated readings inside an actual interval may
 * provide only the relative shape for distributing that total; the shaped
 * allocation is normalized back to the actual difference. Missing, trailing,
 * or inconsistent estimates fall back to day-proportional allocation. Adding
 * a later actual reading retroactively completes earlier months.
 */
class MeterMonthlyConsumption
{
    /**
     * @param  array<int, array{date: string, value: float|int, is_estimated?: bool, is_reset?: bool, id?: int}>  $readings
     * @return array<string, array{year: int, month: int, consumption: float, covered_days: float, days_in_month: int, is_complete: bool}>
     */
    public static function monthly(array $readings): array
    {
        $anchors = [];
        $estimates = [];
        foreach ($readings as $index => $reading) {
            $point = [
                'date' => CarbonImmutable::parse((string) $reading['date'])->startOfDay(),
                'value' => (float) $reading['value'],
                'is_reset' => ! empty($reading['is_reset']),
                'sort' => (int) ($reading['id'] ?? $index),
            ];
            if (! empty($reading['is_estimated'])) {
                $estimates[] = $point;
            } else {
                $anchors[] = $point;
            }
        }

        $sortPoints = function (array $a, array $b): int {
            return $a['date']->timestamp <=> $b['date']->timestamp
                ?: $a['sort'] <=> $b['sort'];
        };
        usort($anchors, $sortPoints);
        usort($estimates, $sortPoints);

        $months = [];
        $previous = null;

        foreach ($anchors as $anchor) {
            if ($previous === null || $anchor['is_reset']) {
                $previous = $anchor;
                continue;
            }

            $diff = $anchor['value'] - $previous['value'];
            if ($diff < 0) {
                // Without a reset marker a lower value may be a meter change,
                // rollover, or typo. Do not invent consumption; start a new
                // segment at this reading.
                $previous = $anchor;
                continue;
            }

            $days = $previous['date']->diffInDays($anchor['date']);
            if ($days === 0) {
                if ($diff > 0) {
                    self::add($months, $anchor['date'], $diff, 0.0);
                }
                $previous = $anchor;
                continue;
            }

            self::allocateInterval($months, $previous, $anchor, $estimates);

            $previous = $anchor;
        }

        foreach ($months as &$month) {
            $month['is_complete'] = $month['covered_days'] >= $month['days_in_month'] - 0.000001;
        }
        unset($month);

        ksort($months);

        return $months;
    }

    /**
     * @param  array<string, array{year: int, month: int, consumption: float, covered_days: float, days_in_month: int, is_complete: bool}>  $months
     * @param  array{date: CarbonImmutable, value: float}  $previous
     * @param  array{date: CarbonImmutable, value: float}  $anchor
     * @param  array<int, array{date: CarbonImmutable, value: float}>  $estimates
     */
    private static function allocateInterval(array &$months, array $previous, array $anchor, array $estimates): void
    {
        $diff = $anchor['value'] - $previous['value'];
        $inside = array_values(array_filter(
            $estimates,
            fn (array $estimate) => $estimate['date']->gt($previous['date'])
                && $estimate['date']->lt($anchor['date'])
        ));

        $points = [$previous, $anchor];
        if ($diff > 0 && $inside !== [] && self::isConsistentShape($previous, $anchor, $inside)) {
            $points = [$previous, ...$inside, $anchor];
        }

        // First allocate the shape (or the day-proportional fallback) into a
        // temporary map, then normalize it to the exact actual difference.
        // Covered days always come from the actual interval, never estimates.
        $raw = [];
        $rawTotal = 0.0;
        for ($i = 0; $i < count($points) - 1; $i++) {
            $from = $points[$i];
            $to = $points[$i + 1];
            $segmentDiff = $to['value'] - $from['value'];
            $segmentDays = $from['date']->diffInDays($to['date']);
            if ($segmentDays === 0) {
                continue;
            }
            $dailyRate = $segmentDiff / $segmentDays;
            $cursor = $from['date'];
            while ($cursor->lt($to['date'])) {
                $monthEnd = $cursor->startOfMonth()->addMonth();
                $segmentEnd = $monthEnd->lt($to['date']) ? $monthEnd : $to['date'];
                $overlapDays = $cursor->diffInDays($segmentEnd);
                if ($overlapDays > 0) {
                    $amount = $dailyRate * $overlapDays;
                    $key = $cursor->format('Y-m');
                    $raw[$key] = ($raw[$key] ?? 0.0) + $amount;
                    $rawTotal += $amount;
                }
                $cursor = $segmentEnd;
            }
        }

        if ($diff > 0 && $rawTotal <= 0) {
            // Zero-shaped pattern: fall back to a flat daily rate.
            $raw = [];
            $days = $previous['date']->diffInDays($anchor['date']);
            $dailyRate = $diff / $days;
            $cursor = $previous['date'];
            while ($cursor->lt($anchor['date'])) {
                $monthEnd = $cursor->startOfMonth()->addMonth();
                $segmentEnd = $monthEnd->lt($anchor['date']) ? $monthEnd : $anchor['date'];
                $overlapDays = $cursor->diffInDays($segmentEnd);
                $raw[$cursor->format('Y-m')] = $dailyRate * $overlapDays;
                $cursor = $segmentEnd;
            }
            $rawTotal = $diff;
        }

        $scale = $diff > 0 && $rawTotal > 0 ? $diff / $rawTotal : 0.0;
        $cursor = $previous['date'];
        while ($cursor->lt($anchor['date'])) {
            $monthEnd = $cursor->startOfMonth()->addMonth();
            $segmentEnd = $monthEnd->lt($anchor['date']) ? $monthEnd : $anchor['date'];
            $overlapDays = $cursor->diffInDays($segmentEnd);
            if ($overlapDays > 0) {
                $key = $cursor->format('Y-m');
                self::add($months, $cursor, ($raw[$key] ?? 0.0) * $scale, (float) $overlapDays);
            }
            $cursor = $segmentEnd;
        }
    }

    /**
     * @param  array{value: float}  $previous
     * @param  array{value: float}  $anchor
     * @param  array<int, array{value: float}>  $inside
     */
    private static function isConsistentShape(array $previous, array $anchor, array $inside): bool
    {
        $last = $previous['value'];
        foreach ($inside as $estimate) {
            if ($estimate['value'] < $last || $estimate['value'] > $anchor['value']) {
                return false;
            }
            $last = $estimate['value'];
        }

        return true;
    }

    /**
     * @param  array<string, array{year: int, month: int, consumption: float, covered_days: float, days_in_month: int, is_complete: bool}>  $months
     */
    private static function add(array &$months, CarbonImmutable $date, float $consumption, float $coveredDays): void
    {
        $key = $date->format('Y-m');
        if (! isset($months[$key])) {
            $months[$key] = [
                'year' => (int) $date->year,
                'month' => (int) $date->month,
                'consumption' => 0.0,
                'covered_days' => 0.0,
                'days_in_month' => (int) $date->daysInMonth,
                'is_complete' => false,
            ];
        }

        $months[$key]['consumption'] += $consumption;
        $months[$key]['covered_days'] += $coveredDays;
    }
}
