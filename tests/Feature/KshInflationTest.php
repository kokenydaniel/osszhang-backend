<?php

namespace Tests\Feature;

use App\Services\KshInflationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * KSH STADAT inflation for the savings page: parsed from the official
 * CSV, cached monthly, stale copy served on outage, honest 503 when
 * nothing is cached (the UI then falls back to the manual value).
 */
class KshInflationTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private function csv(): string
    {
        return implode("\n", [
            'Period;;Food;Total;Consumer price index of pensioners',
            'Corresponding period of the previous year = 100.0%',
            '2026;October;98.9;102.0;101.4',
            ';November;98.9;102.2;101.6',
            ';December;;;;',
            'Previous month = 100.0%',
            '2026;October;99.1;100.4;100.2',
            ';November;100.0;100.3;100.2',
            'December of the previous year = 100.0%',
            '2026;November;99.1;102.1;101.5',
            'Cumulated from the beginning of the year, corresponding period of the previous year = 100,0%',
            '2026;January–November;99.8;101.7;101.4',
        ]);
    }

    public function test_parse_csv_reads_latest_headline_year_over_year_and_month_over_month(): void
    {
        $parsed = KshInflationService::parseCsv($this->csv());

        $this->assertSame('2026-11', $parsed['period']);
        $this->assertSame(2.2, $parsed['year_over_year_percent']);
        $this->assertSame(0.3, $parsed['month_over_month_percent']);
    }

    public function test_parse_csv_rejects_garbage(): void
    {
        $this->expectException(\RuntimeException::class);
        KshInflationService::parseCsv("not;a;table\n1;2;3");
    }

    public function test_endpoint_fetches_once_then_serves_monthly_cache(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        Sanctum::actingAs($this->makeUser($household, ['permissions' => ['budget', 'savings']]));
        Http::fake([KshInflationService::SOURCE_URL => Http::response($this->csv())]);

        $this->getJson('/api/savings/inflation')
            ->assertOk()
            ->assertJsonPath('data.period', '2026-11')
            ->assertJsonPath('data.year_over_year_percent', 2.2)
            ->assertJsonPath('data.month_over_month_percent', 0.3)
            ->assertJsonPath('data.source', 'KSH STADAT 1.2.1.2')
            ->assertJsonPath('data.stale', false);

        // Second call comes from cache: no second KSH download.
        $this->getJson('/api/savings/inflation')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_endpoint_serves_stale_copy_when_ksh_is_down(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        Sanctum::actingAs($this->makeUser($household, ['permissions' => ['budget', 'savings']]));
        Cache::put('ksh.inflation.stale', [
            'period' => '2026-10',
            'year_over_year_percent' => 2.0,
            'month_over_month_percent' => 0.4,
            'source' => 'KSH STADAT 1.2.1.2',
            'source_url' => KshInflationService::TABLE_URL,
            'fetched_at' => '2026-11-10T09:00:00+01:00',
            'stale' => false,
        ], now()->addDays(90));
        Http::fake([KshInflationService::SOURCE_URL => Http::response('', 500)]);

        $this->getJson('/api/savings/inflation')
            ->assertOk()
            ->assertJsonPath('data.period', '2026-10')
            ->assertJsonPath('data.stale', true);
    }

    public function test_endpoint_is_honest_503_without_cache_when_ksh_is_down(): void
    {
        $household = $this->makeHousehold(['savings_enabled' => true]);
        Sanctum::actingAs($this->makeUser($household, ['permissions' => ['budget', 'savings']]));
        Http::fake([KshInflationService::SOURCE_URL => Http::response('', 500)]);

        $this->getJson('/api/savings/inflation')
            ->assertStatus(503)
            ->assertJsonPath('code', 'inflation_unavailable');
    }

    public function test_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/savings/inflation')->assertUnauthorized();
    }
}
