<?php

namespace App\Services\UtilityAgent;

use App\Models\UtilityTariffRule;
use App\Models\UtilityTariffSourceCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Versioned tariff/regulation registry. Rules are seeded from
 * config/utility_agent.php into the database so they carry an
 * effective period, status (active/announced/expired), official source
 * URL and last-checked time. The maintenance cron hash-checks each
 * source: an unchanged source costs nothing (no AI call anywhere in
 * this flow); a changed source only records a check and lets the agent
 * raise a review task — user tariffs are never rewritten silently.
 * A user's own bill/contract values always override registry defaults.
 */
class UtilityTariffService
{
    public static function tablesReady(): bool
    {
        return Schema::hasTable('utility_tariff_rules');
    }

    /** Seed/refresh registry rows from config (idempotent). */
    public function syncFromConfig(): int
    {
        if (! self::tablesReady()) {
            return 0;
        }
        $count = 0;
        foreach ((array) config('utility_agent.tariffs', []) as $rule) {
            $key = hash('sha256', implode('|', [
                $rule['country'] ?? 'HU',
                $rule['service_type'] ?? '',
                $rule['provider_name'] ?? '',
                $rule['contract_type'] ?? '',
                $rule['tariff_name'] ?? '',
                $rule['effective_from'] ?? '',
                $rule['source_url'] ?? '',
            ]));
            UtilityTariffRule::query()->updateOrCreate(
                ['registry_key' => $key],
                [
                    'country' => $rule['country'] ?? 'HU',
                    'service_type' => $rule['service_type'],
                    'provider_name' => $rule['provider_name'] ?? null,
                    'contract_type' => $rule['contract_type'] ?? null,
                    'tariff_name' => $rule['tariff_name'],
                    'effective_from' => $rule['effective_from'],
                    'effective_to' => $rule['effective_to'] ?? null,
                    'status' => $rule['status'] ?? 'active',
                    'source_name' => $rule['source_name'],
                    'source_url' => $rule['source_url'],
                    'values' => $rule['values'] ?? [],
                ],
            );
            $count++;
        }

        return $count;
    }

    /**
     * Rules for the overview, with status resolved against $month:
     * announced = effective in the future, expired = period over.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForOverview(string $month): array
    {
        if (! self::tablesReady()) {
            return [];
        }
        if (UtilityTariffRule::query()->doesntExist()) {
            $this->syncFromConfig();
        }
        $monthStart = CarbonImmutable::createFromFormat('!Y-m', $month)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();

        return UtilityTariffRule::query()
            ->orderBy('service_type')->orderBy('effective_from')
            ->get()
            ->map(fn (UtilityTariffRule $rule) => $this->format($rule, $monthStart, $monthEnd))
            ->all();
    }

    public function format(UtilityTariffRule $rule, ?CarbonImmutable $monthStart = null, ?CarbonImmutable $monthEnd = null): array
    {
        $status = $rule->status;
        if ($monthStart !== null && $monthEnd !== null) {
            if ($rule->effective_from->greaterThan($monthEnd)) {
                $status = 'announced';
            } elseif ($rule->effective_to !== null && $rule->effective_to->lessThan($monthStart)) {
                $status = 'expired';
            } elseif ($status === 'announced' && $rule->effective_from->lessThanOrEqualTo($monthEnd)) {
                $status = 'active';
            }
        }

        return [
            'id' => $rule->id,
            'country' => $rule->country,
            'serviceType' => $rule->service_type,
            'providerName' => $rule->provider_name,
            'contractType' => $rule->contract_type,
            'tariffName' => $rule->tariff_name,
            'effectiveFrom' => $rule->effective_from->format('Y-m-d'),
            'effectiveTo' => $rule->effective_to?->format('Y-m-d'),
            'status' => $status,
            'sourceName' => $rule->source_name,
            'sourceUrl' => $rule->source_url,
            'lastCheckedAt' => $rule->last_checked_at?->toIso8601String(),
            'values' => $rule->values ?? [],
        ];
    }

    /**
     * The rule in force for a service type on a date (old bills keep
     * the old rule, new bills get the new one). Announced future rules
     * are returned separately by announcedFor().
     */
    public function ruleFor(string $serviceType, CarbonImmutable $date, string $country = 'HU'): ?UtilityTariffRule
    {
        if (! self::tablesReady()) {
            return null;
        }
        if (UtilityTariffRule::query()->doesntExist()) {
            $this->syncFromConfig();
        }

        return UtilityTariffRule::query()
            ->where('country', $country)
            ->where('service_type', $serviceType)
            ->whereDate('effective_from', '<=', $date->format('Y-m-d'))
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $date->format('Y-m-d'));
            })
            ->orderByDesc('effective_from')
            ->first();
    }

    /** @return UtilityTariffRule[] rules announced for a future date */
    public function announcedFor(string $serviceType, CarbonImmutable $date, string $country = 'HU'): array
    {
        if (! self::tablesReady()) {
            return [];
        }

        return UtilityTariffRule::query()
            ->where('country', $country)
            ->where('service_type', $serviceType)
            ->whereDate('effective_from', '>', $date->format('Y-m-d'))
            ->orderBy('effective_from')
            ->get()
            ->all();
    }

    /**
     * Hash-check every distinct registry source (cron). Returns
     * counters plus the rules whose source changed since last check.
     * No AI call is made here, changed or not.
     *
     * @return array{checked:int, unchanged:int, changed:int, unavailable:int, changedRuleIds:int[]}
     */
    public function checkSources(): array
    {
        $result = ['checked' => 0, 'unchanged' => 0, 'changed' => 0, 'unavailable' => 0, 'changedRuleIds' => []];
        if (! self::tablesReady()) {
            return $result;
        }
        $this->syncFromConfig();

        $rulesByUrl = UtilityTariffRule::query()->get()->groupBy('source_url');
        foreach ($rulesByUrl as $url => $rules) {
            // The maintenance cron runs hourly; a regulation source
            // only needs a daily hash-check.
            $lastChecked = $rules->max('last_checked_at');
            if ($lastChecked !== null
                && CarbonImmutable::parse($lastChecked)->greaterThan(now()->subHours(20))) {
                continue;
            }
            $result['checked']++;
            $hash = null;
            $status = 'unavailable';
            try {
                $response = Http::timeout(10)
                    ->retry(1, 200, throw: false)
                    ->withHeaders(['User-Agent' => 'Osszhang/1.0 (tariff source check)'])
                    ->get($url);
                if ($response->successful()) {
                    $hash = hash('sha256', $response->body());
                }
            } catch (\Throwable) {
                $hash = null;
            }

            // Counters are per source URL; every rule sharing the URL
            // still gets its own check-log row below.
            $urlCounted = false;
            foreach ($rules as $rule) {
                if ($hash === null) {
                    $status = 'unavailable';
                    if (! $urlCounted) {
                        $result['unavailable']++;
                    }
                } elseif ($rule->source_hash === null) {
                    $status = 'first_seen';
                    if (! $urlCounted) {
                        $result['unchanged']++;
                    }
                } elseif ($rule->source_hash === $hash) {
                    $status = 'unchanged';
                    if (! $urlCounted) {
                        $result['unchanged']++;
                    }
                } else {
                    $status = 'changed';
                    if (! $urlCounted) {
                        $result['changed']++;
                    }
                    $result['changedRuleIds'][] = (int) $rule->id;
                }
                $urlCounted = true;

                UtilityTariffSourceCheck::create([
                    'utility_tariff_rule_id' => $rule->id,
                    'source_url' => $url,
                    'content_hash' => $hash,
                    'status' => $status,
                    'checked_at' => now(),
                ]);
                if ($hash !== null) {
                    $rule->source_hash = $hash;
                }
                $rule->last_checked_at = now();
                $rule->save();
            }
        }

        return $result;
    }
}
