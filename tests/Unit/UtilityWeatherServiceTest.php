<?php

namespace Tests\Unit;

use App\Services\UtilityAgent\UtilityWeatherService;
use Tests\TestCase;

class UtilityWeatherServiceTest extends TestCase
{
    public function test_daily_summary_includes_mean_hottest_day_heat_days_and_heating_degree_days(): void
    {
        $summary = UtilityWeatherService::summarizeDaily([
            'meanTemperatures' => [20.0, 25.0, 10.0, null],
            'maxTemperatures' => [29.9, 30.0, 38.4, null],
        ]);

        $this->assertSame(18.3, $summary['meanTemperature']);
        $this->assertSame(38.4, $summary['maxTemperature']);
        $this->assertSame(2, $summary['heatDays']);
        $this->assertSame(8.0, $summary['heatingDegreeDays']);
    }

    public function test_missing_location_never_falls_back_to_a_national_average(): void
    {
        $summary = (new UtilityWeatherService)->monthlySummaries(null, null, null, 2026);

        $this->assertSame('missing_location', $summary['status']);
        $this->assertCount(12, $summary['months']);
        $this->assertNull($summary['months'][10]['current']);
        $this->assertNull($summary['months'][10]['previous']);
    }
}
