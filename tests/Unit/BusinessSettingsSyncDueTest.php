<?php

namespace Tests\Unit;

use App\Support\BusinessSettings;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BusinessSettingsSyncDueTest extends TestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        $this->now = CarbonImmutable::parse('2026-12-13 11:07:05', 'UTC');
    }

    public function test_off_is_never_due(): void
    {
        $this->assertFalse(BusinessSettings::isSyncDue('off', null, $this->now));
        $this->assertFalse(BusinessSettings::isSyncDue('off', '2020-01-01T00:00:00+00:00', $this->now));
        $this->assertFalse(BusinessSettings::isSyncDue('nonsense', null, $this->now));
    }

    public function test_missing_or_invalid_last_synced_is_due(): void
    {
        $this->assertTrue(BusinessSettings::isSyncDue('hourly', null, $this->now));
        $this->assertTrue(BusinessSettings::isSyncDue('daily', '', $this->now));
        $this->assertTrue(BusinessSettings::isSyncDue('every_6_hours', 'not-a-date', $this->now));
    }

    public function test_hourly_with_cron_jitter_grace(): void
    {
        // Finished at 10:07:40, next hourly run starts 11:07:05: due,
        // even though a full 60 minutes have not quite passed.
        $this->assertTrue(BusinessSettings::isSyncDue('hourly', '2026-12-13T10:07:40+00:00', $this->now));
        $this->assertTrue(BusinessSettings::isSyncDue('hourly', '2026-12-13T10:07:05+00:00', $this->now));
        // Only ~30 minutes ago: not due.
        $this->assertFalse(BusinessSettings::isSyncDue('hourly', '2026-12-13T10:37:05+00:00', $this->now));
        // In the future (clock skew): not due.
        $this->assertFalse(BusinessSettings::isSyncDue('hourly', '2026-12-13T12:07:05+00:00', $this->now));
    }

    public function test_every_6_hours_and_daily_intervals(): void
    {
        $this->assertFalse(BusinessSettings::isSyncDue('every_6_hours', '2026-12-13T06:07:05+00:00', $this->now));
        $this->assertTrue(BusinessSettings::isSyncDue('every_6_hours', '2026-12-13T05:07:05+00:00', $this->now));
        $this->assertFalse(BusinessSettings::isSyncDue('daily', '2026-12-12T12:07:05+00:00', $this->now));
        $this->assertTrue(BusinessSettings::isSyncDue('daily', '2026-12-12T11:07:05+00:00', $this->now));
    }
}
