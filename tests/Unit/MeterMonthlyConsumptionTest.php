<?php

namespace Tests\Unit;

use App\Support\MeterMonthlyConsumption;
use PHPUnit\Framework\TestCase;

class MeterMonthlyConsumptionTest extends TestCase
{
    public function test_irregular_readings_are_allocated_to_calendar_months_by_days(): void
    {
        $monthly = MeterMonthlyConsumption::monthly([
            ['date' => '2026-10-07', 'value' => 13413],
            ['date' => '2026-11-07', 'value' => 13488],
            ['date' => '2026-12-11', 'value' => 13746],
        ]);

        $this->assertEqualsWithDelta(196.6, $monthly['2026-11']['consumption'], 0.1);
        $this->assertTrue($monthly['2026-11']['is_complete']);
        $this->assertFalse($monthly['2026-12']['is_complete']);
        $this->assertEqualsWithDelta(75.9, $monthly['2026-12']['consumption'], 0.1);
    }

    public function test_november_is_partial_until_a_reading_after_november_30_arrives(): void
    {
        $beforeDecemberReading = MeterMonthlyConsumption::monthly([
            ['date' => '2026-09-20', 'value' => 1000],
            ['date' => '2026-10-18', 'value' => 1280],
            ['date' => '2026-11-25', 'value' => 1660],
        ]);

        // November is only covered through the Nov 25 reading here:
        // 24 covered days at the interval's 10 units/day. It must stay
        // partial/preliminary, not a final full-month result.
        $this->assertEqualsWithDelta(240.0, $beforeDecemberReading['2026-11']['consumption'], 0.001);
        $this->assertEquals(24, $beforeDecemberReading['2026-11']['covered_days']);
        $this->assertFalse($beforeDecemberReading['2026-11']['is_complete']);

        $afterDecemberReading = MeterMonthlyConsumption::monthly([
            ['date' => '2026-09-20', 'value' => 1000],
            ['date' => '2026-10-18', 'value' => 1280],
            ['date' => '2026-11-25', 'value' => 1660],
            ['date' => '2026-12-21', 'value' => 1920],
        ]);

        // The Dec 21 actual reading closes November retroactively:
        // Nov 1-25 part (240) + remaining November part (60) = full
        // Nov 1-30 month (300), with all 30 days covered.
        $this->assertEqualsWithDelta(300.0, $afterDecemberReading['2026-11']['consumption'], 0.001);
        $this->assertEquals(30, $afterDecemberReading['2026-11']['covered_days']);
        $this->assertTrue($afterDecemberReading['2026-11']['is_complete']);
        $this->assertEqualsWithDelta(310.0, $afterDecemberReading['2026-10']['consumption'], 0.001);
        $this->assertTrue($afterDecemberReading['2026-10']['is_complete']);
        $this->assertEqualsWithDelta(200.0, $afterDecemberReading['2026-12']['consumption'], 0.001);
        $this->assertFalse($afterDecemberReading['2026-12']['is_complete']);

        // No duplication or loss: Sep-Dec monthly parts add back to the
        // exact actual meter difference 1920 - 1000 = 920.
        $sum = array_sum(array_column($afterDecemberReading, 'consumption'));
        $this->assertEqualsWithDelta(920.0, $sum, 0.000001);
    }

    public function test_inconsistent_estimate_falls_back_and_multiple_readings_count(): void
    {
        $monthly = MeterMonthlyConsumption::monthly([
            ['date' => '2026-01-01', 'value' => 100],
            ['date' => '2026-01-11', 'value' => 130],
            ['date' => '2026-01-15', 'value' => 999, 'is_estimated' => true],
            ['date' => '2026-01-21', 'value' => 170],
            ['date' => '2026-02-01', 'value' => 202],
        ]);

        $this->assertEqualsWithDelta(102.0, $monthly['2026-01']['consumption'], 0.001);
        $this->assertTrue($monthly['2026-01']['is_complete']);
    }

    public function test_estimates_shape_distribution_but_actual_total_is_preserved(): void
    {
        $monthly = MeterMonthlyConsumption::monthly([
            ['date' => '2026-01-01', 'value' => 100],
            ['date' => '2026-02-15', 'value' => 160, 'is_estimated' => true],
            ['date' => '2026-03-01', 'value' => 220],
        ]);

        // Shape: Jan 41.3 / Feb 78.7, unlike flat day allocation (62 / 58),
        // while the sum remains exactly the actual 120 difference.
        $this->assertEqualsWithDelta(41.3, $monthly['2026-01']['consumption'], 0.1);
        $this->assertEqualsWithDelta(78.7, $monthly['2026-02']['consumption'], 0.1);
        $this->assertEqualsWithDelta(
            120.0,
            $monthly['2026-01']['consumption'] + $monthly['2026-02']['consumption'],
            0.000001
        );
        $this->assertTrue($monthly['2026-01']['is_complete']);
        $this->assertTrue($monthly['2026-02']['is_complete']);
    }

    public function test_trailing_estimate_does_not_complete_a_month(): void
    {
        $monthly = MeterMonthlyConsumption::monthly([
            ['date' => '2026-01-01', 'value' => 100],
            ['date' => '2026-01-15', 'value' => 130],
            ['date' => '2026-02-15', 'value' => 190, 'is_estimated' => true],
        ]);

        $this->assertFalse($monthly['2026-01']['is_complete']);
        $this->assertArrayNotHasKey('2026-02', $monthly);
    }

    public function test_interval_spanning_year_boundary_is_split(): void
    {
        $monthly = MeterMonthlyConsumption::monthly([
            ['date' => '2025-12-16', 'value' => 0],
            ['date' => '2026-01-16', 'value' => 310],
        ]);

        $this->assertEqualsWithDelta(160.0, $monthly['2025-12']['consumption'], 0.001);
        $this->assertEqualsWithDelta(150.0, $monthly['2026-01']['consumption'], 0.001);
        $this->assertFalse($monthly['2025-12']['is_complete']);
        $this->assertFalse($monthly['2026-01']['is_complete']);
    }

    public function test_reset_and_negative_diff_do_not_invent_consumption(): void
    {
        $monthly = MeterMonthlyConsumption::monthly([
            ['date' => '2026-01-01', 'value' => 1000],
            ['date' => '2026-02-01', 'value' => 10, 'is_reset' => true],
            ['date' => '2026-03-01', 'value' => 38],
            ['date' => '2026-04-01', 'value' => 20],
            ['date' => '2026-05-01', 'value' => 50],
        ]);

        $this->assertArrayNotHasKey('2026-01', $monthly);
        $this->assertEqualsWithDelta(28.0, $monthly['2026-02']['consumption'], 0.001);
        $this->assertArrayNotHasKey('2026-03', $monthly);
        $this->assertEqualsWithDelta(30.0, $monthly['2026-04']['consumption'], 0.001);
    }

    public function test_no_data_and_single_reading_return_no_months(): void
    {
        $this->assertSame([], MeterMonthlyConsumption::monthly([]));
        $this->assertSame([], MeterMonthlyConsumption::monthly([
            ['date' => '2026-01-01', 'value' => 100],
        ]));
    }
}
