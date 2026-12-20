<?php

namespace App\Services\UtilityAgent;

use App\Models\Household;
use App\Models\Meter;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilityAgentReminder;
use App\Models\UtilityAgentTask;
use App\Models\UtilityServiceRecord;
use App\Models\UtilityTariffRule;
use App\Services\AuditLogService;
use App\Services\EncryptedRecordService;
use App\Services\HouseholdCipherService;
use App\Services\PushNotifications\PushNotificationService;
use App\Services\PushNotifications\PushPayload;
use App\Services\PushNotifications\PushSender;
use App\Support\HouseholdRole;
use App\Support\UtilityAgentFields;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Deterministic utility agent: forecast, quota, weather comparison,
 * anomalies and decision tasks. No AI call is made here — every number
 * is computed from the household's own bills/meters and the versioned
 * tariff registry, with the formula and inputs in the response.
 *
 * Tasks are raised only when a decision is needed, deduplicated by a
 * stable fingerprint, and every approved action is an internal,
 * logged, undoable step (reminder, advance suggestion recorded on the
 * service, saved message draft, bill-check tick). Nothing is ever sent
 * to an external provider and no contract is modified.
 */
class UtilityAgentService
{
    public function __construct(
        private readonly UtilityServiceManager $services,
        private readonly UtilityWeatherService $weather,
        private readonly UtilityTariffService $tariffs,
        private readonly UtilityDocumentService $documents,
        private readonly EncryptedRecordService $crypto,
        private readonly HouseholdCipherService $cipher,
        private readonly AuditLogService $audit,
        private readonly PushNotificationService $push,
        private readonly PushSender $pushSender,
    ) {}

    /** @return array<string, mixed> overview payload (see API contract) */
    public function overview(Household $household, ?User $viewer, string $month): array
    {
        $partial = $viewer !== null && $viewer->role === HouseholdRole::PARTIAL;
        $visibleBillIds = $partial
            ? $this->services->visibleBillIdsForPartial($household, $viewer)
            : null;

        $analysis = $this->analyze($household, $month, $visibleBillIds);

        // Findings become tasks only on an editor's overview or the
        // cron run; readers/partial members never mutate state.
        if ($viewer === null || HouseholdRole::canEdit($viewer)) {
            $this->syncTasks($household, $month, $analysis['taskCandidates']);
        }

        $share = $partial ? $this->partialShare($household, $viewer, $visibleBillIds) : 1.0;

        $serviceRows = [];
        foreach ($analysis['services'] as $row) {
            if ($visibleBillIds !== null && $row['visibleBillCount'] === 0) {
                continue;
            }
            $forecast = $row['forecast'];
            if ($partial && $forecast !== null) {
                foreach (['expectedAmount', 'lowAmount', 'highAmount'] as $key) {
                    $forecast[$key] = $forecast[$key] === null ? null : round($forecast[$key] * $share, 2);
                }
            }
            $quota = $row['quota'];
            if ($partial && $quota !== null && ($quota['quotaRemovalImpact'] ?? null) !== null) {
                $quota['quotaRemovalImpact'] = round($quota['quotaRemovalImpact'] * $share, 2);
            }
            $anomalies = $row['anomalies'];
            if ($partial) {
                $anomalies = array_map(function (array $anomaly) use ($share) {
                    if (($anomaly['financialImpact'] ?? null) !== null) {
                        $anomaly['financialImpact'] = round($anomaly['financialImpact'] * $share, 2);
                    }

                    return $anomaly;
                }, $anomalies);
            }
            $serviceRows[] = [
                'serviceId' => $row['serviceId'],
                'serviceType' => $row['serviceType'],
                'linkedBillCount' => $visibleBillIds === null ? $row['linkedBillCount'] : $row['visibleBillCount'],
                'forecast' => $forecast,
                'weather' => $row['weather'],
                'quota' => $quota,
                'anomalies' => $anomalies,
            ];
        }

        $visibleServiceIds = array_map(fn (array $row) => $row['serviceId'], $serviceRows);
        $tasks = $this->listTasks($household, $partial ? $visibleServiceIds : null, $share);

        return [
            'generatedAt' => CarbonImmutable::now('Europe/Budapest')->toIso8601String(),
            'month' => $month,
            'services' => $serviceRows,
            'tariffs' => $this->tariffs->listForOverview($month),
            'tasks' => $tasks,
            'usage' => $this->documents->usage($household),
        ];
    }

    // -----------------------------------------------------------------
    // Analysis
    // -----------------------------------------------------------------

    /**
     * @param  int[]|null  $visibleBillIds
     * @return array{services: array, taskCandidates: array}
     */
    private function analyze(Household $household, string $month, ?array $visibleBillIds = null): array
    {
        $monthStart = CarbonImmutable::createFromFormat('!Y-m', $month)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();

        $bills = Utility::query()->where('household_id', $household->id)
            ->orderBy('due_date')->orderBy('id')->get()
            ->map(fn (Utility $bill) => $this->crypto->formatUtility($bill, $household))
            ->all();
        $billsByService = [];
        foreach ($bills as $bill) {
            if ($bill['serviceId'] !== null) {
                $billsByService[$bill['serviceId']][] = $bill;
            }
        }

        $meters = Meter::query()->where('household_id', $household->id)
            ->with('readings')->orderBy('id')->get();

        $rows = [];
        $candidates = [];

        $serviceRecords = UtilityServiceManager::tablesReady()
            ? UtilityServiceRecord::query()->where('household_id', $household->id)->orderBy('id')->get()
            : collect();

        foreach ($serviceRecords as $record) {
            $fields = $this->services->fields($record, $household);
            if (preg_match('/internet|wi-?fi|szélessáv|szelessav/iu', (string) ($fields['name'] ?? '')) === 1) {
                continue;
            }
            $serviceBills = $billsByService[$record->id] ?? [];
            $visibleCount = $visibleBillIds === null
                ? count($serviceBills)
                : count(array_filter($serviceBills, fn (array $b) => in_array($b['id'], $visibleBillIds, true)));

            $rule = $this->tariffs->ruleFor($record->service_type, $monthStart);
            $quota = $this->quota($record, $fields, $serviceBills, $monthStart, $rule);
            $weather = $this->weatherFor($record, $fields, $serviceBills, $month);
            $forecast = $this->forecast($record, $fields, $serviceBills, $monthStart, $quota, $weather);
            $anomalies = $this->anomalies($record, $fields, $serviceBills, $quota);

            $rows[] = [
                'serviceId' => $record->id,
                'serviceType' => $record->service_type,
                'linkedBillCount' => count($serviceBills),
                'visibleBillCount' => $visibleCount,
                'forecast' => $forecast,
                'weather' => $weather,
                'quota' => $quota,
                'anomalies' => $anomalies,
            ];

            foreach ($anomalies as $anomaly) {
                $candidates[] = $this->candidate($record, $month, $anomaly);
            }
            if ($quota !== null && in_array($quota['status'], ['warning', 'exceeded'], true)) {
                $candidates[] = $this->candidate($record, $month, [
                    'type' => 'quota_exhaustion',
                    'title' => 'A kedvezményes keret '.($quota['status'] === 'exceeded' ? 'elfogyott' : 'hamarosan elfogy'),
                    'summary' => sprintf(
                        'Eddig %s %s fogyott a %s %s keretből, maradt %s %s%s.',
                        $this->num($quota['used']), $quota['unit'],
                        $this->num($quota['limit']), $quota['unit'],
                        $this->num($quota['remaining']), $quota['unit'],
                        $quota['exhaustionDate'] ? ', várható kimerülés: '.$quota['exhaustionDate'] : '',
                    ),
                    'financialImpact' => $quota['quotaRemovalImpact'],
                    'confidence' => 0.85,
                    'source' => 'Saját számlák és a szolgáltatás kerete',
                    'sourceDate' => $monthEnd->format('Y-m-d'),
                    'preparedAction' => [
                        'kind' => 'create_reminder',
                        'label' => 'Emlékeztető a keret kimerülése elé',
                        'payload' => [
                            'remindAt' => $quota['exhaustionDate']
                                ? CarbonImmutable::parse($quota['exhaustionDate'])->subDays(14)->format('Y-m-d')
                                : $monthEnd->addDays(7)->format('Y-m-d'),
                            'title' => 'Kedvezményes keret ellenőrzése',
                        ],
                    ],
                ]);
            }

            // Announced tariff/regulation change for this service type.
            foreach ($this->tariffs->announcedFor($record->service_type, $monthStart) as $announced) {
                $candidates[] = $this->candidate($record, $month, [
                    'type' => 'tariff_change',
                    'title' => 'Bejelentett díjszabás-változás',
                    'summary' => sprintf(
                        '%s: %s, hatályos %s-tól. A saját tarifádat nem írtam át; ellenőrizd a számládon.',
                        $announced->tariff_name,
                        $announced->source_name,
                        $announced->effective_from->format('Y-m-d'),
                    ),
                    'financialImpact' => $quota['quotaRemovalImpact'] ?? null,
                    'confidence' => 0.9,
                    'source' => $announced->source_name,
                    'sourceDate' => $announced->effective_from->format('Y-m-d'),
                    'preparedAction' => [
                        'kind' => 'bill_check',
                        'label' => 'Ellenőrzési lépés kipipálása',
                        'payload' => ['checklistItem' => 'Új díjszabás összevetése a számlával'],
                    ],
                    'fingerprintExtra' => 'rule-'.$announced->id,
                ]);
            }

            // Scenario: what if the discounted quota disappeared?
            $removalImpact = $quota['quotaRemovalImpact'] ?? null;
            if ($removalImpact !== null && $removalImpact > 5000
                && ($quota['status'] !== 'ok'
                    || $this->tariffs->announcedFor($record->service_type, $monthStart) !== [])) {
                $candidates[] = $this->candidate($record, $month, [
                    'type' => 'settlement_impact',
                    'title' => 'Elszámolási hatás: kedvezményes keret nélkül',
                    'summary' => sprintf(
                        'Ha a kedvezményes keret megszűnne, az eddigi kedvezményes mennyiség (%s %s) a keret feletti áron kb. %s Ft-tal kerülne többe.',
                        $this->num(min($quota['used'], $quota['limit'])), $quota['unit'],
                        $this->num($removalImpact),
                    ),
                    'financialImpact' => $removalImpact,
                    'confidence' => 0.75,
                    'source' => 'Saját egységárak és fogyasztás (forgatókönyv)',
                    'sourceDate' => $monthEnd->format('Y-m-d'),
                    'preparedAction' => $fields['advanceAmount'] !== null
                        ? [
                            'kind' => 'set_advance_suggestion',
                            'label' => 'Átalányjavaslat rögzítése',
                            'payload' => [
                                'suggestedAdvanceAmount' => round(($fields['advanceAmount'] + $removalImpact / 12) / 100) * 100,
                                'previousAdvanceAmount' => $fields['advanceAmount'],
                            ],
                        ]
                        : [
                            'kind' => 'create_reminder',
                            'label' => 'Emlékeztető létrehozása',
                            'payload' => [
                                'remindAt' => $monthEnd->addDays(7)->format('Y-m-d'),
                                'title' => 'Elszámolási hatás áttekintése',
                            ],
                        ],
                ]);
            }
        }

        // Meter reading due (current month only).
        $today = CarbonImmutable::today('Europe/Budapest');
        if ($month === $today->format('Y-m')) {
            $reminderDay = (int) ($household->resolvedMetersSettings()['reading_reminder_day'] ?? 5);
            if ($reminderDay > 0 && $today->day >= $reminderDay) {
                foreach ($meters as $meter) {
                    $hasReading = $meter->readings->contains(
                        fn ($reading) => (int) $reading->year === $today->year && (int) $reading->month === $today->month
                    );
                    if ($hasReading) {
                        continue;
                    }
                    $resolved = $this->crypto->meterResolved($meter, $household);
                    $record = $meter->utility_service_id
                        ? $serviceRecords->firstWhere('id', (int) $meter->utility_service_id)
                        : null;
                    $candidates[] = [
                        'serviceId' => $record?->id,
                        'type' => 'reading_due',
                        'fingerprint' => $this->fingerprint('reading_due', $record?->id, $month, null, 'meter-'.$meter->id),
                        'title' => 'Óra-leolvasás esedékes',
                        'summary' => sprintf(
                            'A(z) %s órához ebben a hónapban még nincs leolvasás.',
                            (string) ($resolved['name'] ?? 'közmű'),
                        ),
                        'financialImpact' => null,
                        'confidence' => 0.95,
                        'source' => 'Saját óra-leolvasások',
                        'sourceDate' => $today->format('Y-m-d'),
                        'preparedAction' => [
                            'kind' => 'create_reminder',
                            'label' => 'Emlékeztető létrehozása',
                            'payload' => [
                                'remindAt' => $today->addDays(1)->format('Y-m-d'),
                                'title' => 'Óra-leolvasás rögzítése',
                            ],
                        ],
                    ];
                }
            }
        }

        return ['services' => $rows, 'taskCandidates' => $candidates];
    }

    private function weatherFor(UtilityServiceRecord $record, array $fields, array $bills, string $month): ?array
    {
        // Weather only matters for heating (gas) and solar production;
        // other services still get a summary when a location is set.
        $consumption = $this->consumptionForMonth($bills, $month);
        $previousMonth = CarbonImmutable::createFromFormat('!Y-m', $month)->subYear()->format('Y-m');
        $previousConsumption = $this->consumptionForMonth($bills, $previousMonth);

        $summary = $this->weather->monthSummary(
            $fields['weatherLatitude'],
            $fields['weatherLongitude'],
            $fields['weatherLocationLabel'],
            $month,
            $consumption,
            $previousConsumption,
        );

        return $summary;
    }

    private function consumptionForMonth(array $bills, string $month): ?float
    {
        foreach ($bills as $bill) {
            $periodMonth = substr((string) ($bill['periodEnd'] ?? $bill['dueDate'] ?? ''), 0, 7);
            $actual = UtilityAgentFields::actualConsumptionQuantity($bill);
            if ($periodMonth === $month && $actual !== null) {
                return $actual;
            }
        }

        return null;
    }

    private function forecast(
        UtilityServiceRecord $record,
        array $fields,
        array $bills,
        CarbonImmutable $monthStart,
        ?array $quota,
        ?array $weather,
    ): ?array {
        $consumptions = array_values(array_filter(
            array_map(fn (array $b) => UtilityAgentFields::actualConsumptionQuantity($b), $bills),
            fn ($v) => $v !== null && $v > 0,
        ));
        $amounts = array_values(array_filter(
            array_map(fn (array $b) => (float) $b['total'], $bills),
            fn ($v) => $v > 0,
        ));
        $points = max(count($consumptions), count($amounts));
        $unit = $fields['unit'] ?? ($bills !== [] ? ($bills[array_key_last($bills)]['consumptionUnit'] ?? null) : null);

        if ($points < 2) {
            return [
                'status' => 'insufficient',
                'expectedAmount' => null,
                'lowAmount' => null,
                'highAmount' => null,
                'expectedConsumption' => null,
                'unit' => $unit,
                'formula' => 'Legalább 2 összekötött számla kell az előrejelzéshez; most '.$points.' van.',
                'confidence' => 0.1,
                'inputs' => [['label' => 'Összekötött számlák', 'value' => count($bills)]],
            ];
        }

        $status = $points >= 4 ? 'ready' : 'learning';
        $recentConsumptions = array_slice($consumptions, -6);
        $recentAmounts = array_slice($amounts, -6);
        $medianConsumption = $recentConsumptions !== [] ? self::median($recentConsumptions) : null;
        $medianAmount = $recentAmounts !== [] ? self::median($recentAmounts) : null;

        $expectedConsumption = $medianConsumption;
        $weatherNote = '';
        if ($record->service_type === 'gas' && $medianConsumption !== null
            && ($weather['heatingDegreeDays'] ?? null) !== null
            && ($weather['previousHeatingDegreeDays'] ?? null) !== null
            && $weather['previousHeatingDegreeDays'] > 0) {
            $lastYear = $this->consumptionForMonth(
                $bills,
                $monthStart->subYear()->format('Y-m'),
            );
            if ($lastYear !== null && $lastYear > 0) {
                $weatherAdjusted = $lastYear * $weather['heatingDegreeDays'] / $weather['previousHeatingDegreeDays'];
                $expectedConsumption = round(($medianConsumption + $weatherAdjusted) / 2, 2);
                $weatherNote = sprintf(
                    ' Időjárás-korrigálva: tavaly ilyenkor %s, fűtési foknap %s vs %s.',
                    $this->num($lastYear),
                    $this->num($weather['heatingDegreeDays']),
                    $this->num($weather['previousHeatingDegreeDays']),
                );
            }
        }

        $discountedPrice = $fields['discountedUnitPrice']
            ?? $this->lastBillValue($bills, 'discountedUnitPrice');
        $overPrice = $fields['overLimitUnitPrice']
            ?? $this->lastBillValue($bills, 'overLimitUnitPrice');
        $baseFee = $fields['baseFee'] ?? $this->lastBillValue($bills, 'baseFee') ?? 0.0;

        $expectedAmount = null;
        $formula = '';
        if ($expectedConsumption !== null && ($discountedPrice !== null || $overPrice !== null)) {
            $discountedQty = $quota !== null
                ? min($expectedConsumption, max(0.0, (float) $quota['remaining']))
                : $expectedConsumption;
            $overQty = max(0.0, $expectedConsumption - $discountedQty);
            $expectedAmount = round(
                $baseFee
                + $discountedQty * ($discountedPrice ?? $overPrice ?? 0)
                + $overQty * ($overPrice ?? $discountedPrice ?? 0),
                2,
            );
            $formula = sprintf(
                'Alapdíj %s Ft + kedvezményes %s %s × %s Ft + keret feletti %s %s × %s Ft.%s',
                $this->num($baseFee),
                $this->num($discountedQty), $unit ?? '',
                $this->num($discountedPrice ?? $overPrice ?? 0),
                $this->num($overQty), $unit ?? '',
                $this->num($overPrice ?? $discountedPrice ?? 0),
                $weatherNote,
            );
        } elseif ($medianAmount !== null) {
            $expectedAmount = round($medianAmount, 2);
            $formula = sprintf(
                'Az utolsó %d számla mediánja: %s Ft.%s',
                count($recentAmounts),
                $this->num($medianAmount),
                $weatherNote,
            );
        }

        $spread = $status === 'ready' ? 0.10 : 0.15;

        return [
            'status' => $status,
            'expectedAmount' => $expectedAmount,
            'lowAmount' => $expectedAmount === null ? null : round($expectedAmount * (1 - $spread), 2),
            'highAmount' => $expectedAmount === null ? null : round($expectedAmount * (1 + $spread), 2),
            'expectedConsumption' => $expectedConsumption === null ? null : round($expectedConsumption, 2),
            'unit' => $unit,
            'formula' => $formula,
            'confidence' => $status === 'ready' ? 0.8 : 0.55,
            'inputs' => [
                ['label' => 'Összekötött számlák', 'value' => count($bills)],
                ['label' => 'Fogyasztási adatpontok', 'value' => count($consumptions)],
                ['label' => 'Medián fogyasztás', 'value' => $medianConsumption],
                ['label' => 'Medián számlaösszeg', 'value' => $medianAmount],
            ],
        ];
    }

    private function quota(
        UtilityServiceRecord $record,
        array $fields,
        array $bills,
        CarbonImmutable $monthStart,
        ?UtilityTariffRule $rule,
    ): ?array {
        $unit = $fields['unit'] ?? ($rule?->values['unit'] ?? null);
        $limit = $fields['discountedLimit'];
        $periodStartMonth = 1;
        if ($limit === null && $rule !== null) {
            $values = $rule->values ?? [];
            if (($values['unit'] ?? null) === $unit || $unit === null) {
                $limit = isset($values['discountedLimitAnnual']) ? (float) $values['discountedLimitAnnual'] : null;
                $unit = $values['unit'] ?? $unit;
            } elseif ($unit === 'MJ' && isset($values['discountedLimitAnnualMj'])) {
                $limit = (float) $values['discountedLimitAnnualMj'];
            }
            $periodStartMonth = (int) ($values['quotaPeriodStartMonth'] ?? 1);
        }
        if ($limit === null || $limit <= 0) {
            return null;
        }

        // Quota year (e.g. 1 Aug – 31 Jul for HU universal service).
        $periodStart = $monthStart->setMonth($periodStartMonth)->startOfMonth();
        if ($monthStart->lessThan($periodStart)) {
            $periodStart = $periodStart->subYear();
        }
        $periodEnd = $periodStart->addYear()->subDay();
        $monthEnd = $monthStart->endOfMonth();

        $used = 0.0;
        $counted = 0;
        foreach ($bills as $bill) {
            $actual = UtilityAgentFields::actualConsumptionQuantity($bill);
            if ($actual === null) {
                continue;
            }
            $date = (string) ($bill['periodEnd'] ?? $bill['dueDate'] ?? '');
            if ($date >= $periodStart->format('Y-m-d') && $date <= $monthEnd->format('Y-m-d')) {
                $used += $actual;
                $counted++;
            }
        }
        if ($counted === 0) {
            return null;
        }

        $remaining = round($limit - $used, 2);
        $consumptions = array_values(array_filter(
            array_map(fn (array $b) => UtilityAgentFields::actualConsumptionQuantity($b), $bills),
            fn ($v) => $v !== null && $v > 0,
        ));
        $avgMonthly = $consumptions !== [] ? self::median(array_slice($consumptions, -6)) : null;

        $exhaustionDate = null;
        if ($remaining <= 0) {
            $exhaustionDate = $monthEnd->format('Y-m-d');
        } elseif ($avgMonthly !== null && $avgMonthly > 0) {
            $monthsLeft = $remaining / $avgMonthly;
            $candidate = $monthEnd->addDays((int) round($monthsLeft * 30.44));
            $exhaustionDate = $candidate->lessThanOrEqualTo($periodEnd)
                ? $candidate->format('Y-m-d')
                : null;
        }

        $status = $remaining <= 0
            ? 'exceeded'
            : (($exhaustionDate !== null || $used / $limit >= 0.8) ? 'warning' : 'ok');

        $discountedPrice = $fields['discountedUnitPrice'] ?? $this->lastBillValue($bills, 'discountedUnitPrice');
        $overPrice = $fields['overLimitUnitPrice'] ?? $this->lastBillValue($bills, 'overLimitUnitPrice');
        $removalImpact = ($discountedPrice !== null && $overPrice !== null && $overPrice > $discountedPrice)
            ? round(min($used, $limit) * ($overPrice - $discountedPrice), 2)
            : null;

        return [
            'limit' => round($limit, 2),
            'used' => round($used, 2),
            'remaining' => $remaining,
            'unit' => $unit,
            'exhaustionDate' => $exhaustionDate,
            'status' => $status,
            'periodStart' => $periodStart->format('Y-m-d'),
            'periodEnd' => $periodEnd->format('Y-m-d'),
            'quotaRemovalImpact' => $removalImpact,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function anomalies(UtilityServiceRecord $record, array $fields, array $bills, ?array $quota): array
    {
        $anomalies = [];
        $withConsumption = array_values(array_filter(
            $bills,
            fn (array $b) => (UtilityAgentFields::actualConsumptionQuantity($b) ?? 0) > 0,
        ));

        if (count($withConsumption) >= 4) {
            $latest = $withConsumption[array_key_last($withConsumption)];
            $previous = array_slice($withConsumption, 0, -1);
            $median = self::median(array_map(fn (array $b) => UtilityAgentFields::actualConsumptionQuantity($b) ?? 0.0, array_slice($previous, -6)));
            $latestActual = UtilityAgentFields::actualConsumptionQuantity($latest) ?? 0.0;
            if ($median > 0 && abs($latestActual / $median - 1) > 0.4) {
                $unitPrice = $fields['overLimitUnitPrice'] ?? $fields['discountedUnitPrice']
                    ?? $latest['overLimitUnitPrice'] ?? $latest['discountedUnitPrice'] ?? null;
                $anomalies[] = [
                    'type' => 'unusual_consumption',
                    'title' => 'Szokatlan fogyasztás',
                    'summary' => sprintf(
                        'A legutóbbi fogyasztás %s %s, a korábbi medián %s %s (%+d%%).',
                        $this->num($latestActual), $latest['consumptionUnit'] ?? $fields['unit'] ?? '',
                        $this->num($median), $latest['consumptionUnit'] ?? $fields['unit'] ?? '',
                        (int) round(($latestActual / $median - 1) * 100),
                    ),
                    'financialImpact' => $unitPrice === null
                        ? null
                        : round(abs($latestActual - $median) * $unitPrice, 2),
                    'confidence' => 0.7,
                    'source' => 'Saját számlák fogyasztása',
                    'sourceDate' => $latest['periodEnd'] ?? $latest['dueDate'],
                    'preparedAction' => [
                        'kind' => 'bill_check',
                        'label' => 'Ellenőrzési lépés kipipálása',
                        'payload' => ['checklistItem' => 'Óraállás és időszak ellenőrzése a számlán'],
                    ],
                ];
            }
        }

        if ($bills !== []) {
            $latest = $bills[array_key_last($bills)];
            $discountedQty = $latest['discountedQuantity'];
            $overQty = $latest['overLimitQuantity'];
            $discountedPrice = $latest['discountedUnitPrice'] ?? $fields['discountedUnitPrice'];
            $overPrice = $latest['overLimitUnitPrice'] ?? $fields['overLimitUnitPrice'];
            $baseFee = $latest['baseFee'] ?? $fields['baseFee'] ?? 0.0;
            if ($discountedQty !== null && $overQty !== null
                && $discountedPrice !== null && $overPrice !== null
                && (float) $latest['total'] > 0) {
                $expected = $baseFee + $discountedQty * $discountedPrice + $overQty * $overPrice;
                $diff = (float) $latest['total'] - $expected;
                if (abs($diff) > max(500.0, 0.10 * (float) $latest['total'])) {
                    $anomalies[] = [
                        'type' => 'bill_mismatch',
                        'title' => 'A számla összege nem egyezik a díjtételekkel',
                        'summary' => sprintf(
                            'A számla %s Ft, a díjtételekből %s Ft jön ki (eltérés %s Ft).',
                            $this->num((float) $latest['total']),
                            $this->num($expected),
                            $this->num($diff),
                        ),
                        'financialImpact' => round(abs($diff), 2),
                        'confidence' => 0.8,
                        'source' => 'Számla díjtételei',
                        'sourceDate' => $latest['dueDate'],
                        'preparedAction' => [
                            'kind' => 'save_message_draft',
                            'label' => 'Üzenetvázlat mentése',
                            'payload' => [
                                'draft' => sprintf(
                                    'Tisztelt Ügyfélszolgálat! A %s esedékességű számlám összege (%s Ft) nem egyezik a díjtételekből számolt összeggel (%s Ft). Kérem az ellenőrzését.',
                                    (string) $latest['dueDate'],
                                    $this->num((float) $latest['total']),
                                    $this->num($expected),
                                ),
                            ],
                        ],
                    ];
                }
            }
        }

        $amounts = array_values(array_filter(
            array_map(fn (array $b) => (float) $b['total'], $bills),
            fn ($v) => $v > 0,
        ));
        if ($fields['advanceAmount'] !== null && count($amounts) >= 3) {
            $medianAmount = self::median(array_slice($amounts, -6));
            $diff = $medianAmount - $fields['advanceAmount'];
            if (abs($diff) > max(1000.0, 0.2 * $fields['advanceAmount'])) {
                $suggested = round($medianAmount / 100) * 100;
                $anomalies[] = [
                    'type' => 'advance_mismatch',
                    'title' => 'Az átalány eltér a tényleges számláktól',
                    'summary' => sprintf(
                        'Az átalány %s Ft, a számlák mediánja %s Ft. Javasolt átalány: %s Ft.',
                        $this->num($fields['advanceAmount']),
                        $this->num($medianAmount),
                        $this->num($suggested),
                    ),
                    'financialImpact' => round(abs($diff) * 12, 2),
                    'confidence' => 0.75,
                    'source' => 'Saját számlák mediánja',
                    'sourceDate' => $bills[array_key_last($bills)]['dueDate'] ?? null,
                    'preparedAction' => [
                        'kind' => 'set_advance_suggestion',
                        'label' => 'Átalányjavaslat rögzítése',
                        'payload' => [
                            'suggestedAdvanceAmount' => $suggested,
                            'previousAdvanceAmount' => $fields['advanceAmount'],
                        ],
                    ],
                ];
            }
        }

        return $anomalies;
    }

    // -----------------------------------------------------------------
    // Tasks
    // -----------------------------------------------------------------

    private function candidate(UtilityServiceRecord $record, string $month, array $anomaly): array
    {
        return [
            'serviceId' => $record->id,
            'type' => $anomaly['type'],
            'fingerprint' => $this->fingerprint(
                $anomaly['type'],
                $record->id,
                $month,
                $anomaly['financialImpact'] ?? null,
                $anomaly['fingerprintExtra'] ?? '',
            ),
            'title' => $anomaly['title'],
            'summary' => $anomaly['summary'],
            'financialImpact' => $anomaly['financialImpact'] ?? null,
            'confidence' => $anomaly['confidence'] ?? 0.7,
            'source' => $anomaly['source'] ?? 'Saját adatok',
            'sourceDate' => $anomaly['sourceDate'] ?? null,
            'preparedAction' => $anomaly['preparedAction'],
        ];
    }

    private function fingerprint(string $type, ?int $serviceId, string $month, ?float $impact, string $extra = ''): string
    {
        $impactBucket = $impact === null ? 'na' : (string) (int) round($impact / 500);

        return hash('sha256', implode('|', [$type, (string) $serviceId, $month, $impactBucket, $extra]));
    }

    /**
     * Upsert task candidates. An existing task with the same
     * fingerprint is left untouched whatever its status — dismissed
     * and snoozed findings never come back unchanged.
     *
     * @return UtilityAgentTask[] newly created tasks
     */
    public function syncTasks(Household $household, string $month, array $candidates): array
    {
        if (! UtilityServiceManager::tablesReady()) {
            return [];
        }
        $created = [];
        foreach ($candidates as $candidate) {
            $existing = UtilityAgentTask::query()
                ->where('household_id', $household->id)
                ->where('fingerprint', $candidate['fingerprint'])
                ->first();
            if ($existing !== null) {
                continue;
            }
            $task = new UtilityAgentTask([
                'household_id' => $household->id,
                'utility_service_id' => $candidate['serviceId'],
                'type' => $candidate['type'],
                'fingerprint' => $candidate['fingerprint'],
                'status' => UtilityAgentTask::STATUS_OPEN,
            ]);
            $this->persistTaskPayload($task, $household, [
                'title' => $candidate['title'],
                'summary' => $candidate['summary'],
                'financialImpact' => $candidate['financialImpact'],
                'confidence' => $candidate['confidence'],
                'source' => $candidate['source'],
                'sourceDate' => $candidate['sourceDate'],
                'preparedAction' => $candidate['preparedAction'],
            ]);
            $task->save();
            $created[] = $task;
        }

        return $created;
    }

    /** @param int[]|null $visibleServiceIds */
    public function listTasks(Household $household, ?array $visibleServiceIds = null, float $share = 1.0): array
    {
        if (! UtilityServiceManager::tablesReady()) {
            return [];
        }

        return UtilityAgentTask::query()
            ->where('household_id', $household->id)
            ->whereIn('status', [
                UtilityAgentTask::STATUS_OPEN,
                UtilityAgentTask::STATUS_APPROVED,
                UtilityAgentTask::STATUS_SNOOZED,
            ])
            ->when($visibleServiceIds !== null, fn ($q) => $q->whereIn('utility_service_id', $visibleServiceIds ?: [0]))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            ->map(fn (UtilityAgentTask $task) => $this->formatTask($task, $household, $share))
            ->all();
    }

    public function formatTask(UtilityAgentTask $task, Household $household, float $share = 1.0): array
    {
        $payload = $this->taskPayload($task, $household);
        $impact = $payload['financialImpact'] ?? null;

        return [
            'id' => $task->id,
            'type' => $task->type,
            'serviceId' => $task->utility_service_id !== null ? (int) $task->utility_service_id : null,
            'title' => $payload['title'] ?? '',
            'summary' => $payload['summary'] ?? '',
            'financialImpact' => $impact === null ? null : round((float) $impact * $share, 2),
            'confidence' => $payload['confidence'] ?? null,
            'source' => $payload['source'] ?? null,
            'sourceDate' => $payload['sourceDate'] ?? null,
            'status' => $task->status,
            'preparedAction' => $payload['preparedAction'] ?? ['kind' => 'bill_check', 'label' => '', 'payload' => []],
            'snoozedUntil' => $task->snoozed_until?->toIso8601String(),
            'createdAt' => $task->created_at?->toIso8601String(),
            'updatedAt' => $task->updated_at?->toIso8601String(),
        ];
    }

    public function approve(Household $household, User $user, int $taskId): array
    {
        $task = $this->findTask($household, $taskId);
        abort_unless($task->status === UtilityAgentTask::STATUS_OPEN, 422, 'Csak nyitott teendő hagyható jóvá.');
        $payload = $this->taskPayload($task, $household);
        $action = $payload['preparedAction'] ?? [];
        $kind = $action['kind'] ?? 'bill_check';
        $actionPayload = is_array($action['payload'] ?? null) ? $action['payload'] : [];

        $undo = ['kind' => $kind];
        switch ($kind) {
            case 'create_reminder':
                $reminder = new UtilityAgentReminder([
                    'household_id' => $household->id,
                    'utility_service_id' => $task->utility_service_id,
                    'utility_agent_task_id' => $task->id,
                    'remind_at' => $actionPayload['remindAt'] ?? now()->addDays(7),
                    'status' => 'active',
                ]);
                $this->cipher->ensureCipherKey($household);
                $reminder->encrypted_payload = $this->cipher->encrypt($household, [
                    'title' => $actionPayload['title'] ?? ($payload['title'] ?? 'Emlékeztető'),
                ]);
                $reminder->save();
                $undo['reminderId'] = $reminder->id;
                break;
            case 'set_advance_suggestion':
                $service = $task->utility_service_id
                    ? UtilityServiceRecord::query()->where('household_id', $household->id)
                        ->find($task->utility_service_id)
                    : null;
                abort_if($service === null, 422, 'A szolgáltatás már nem létezik.');
                $fields = $this->services->fields($service, $household);
                $undo['previousAdvanceAmount'] = $fields['advanceAmount'];
                $fields['advanceAmount'] = isset($actionPayload['suggestedAdvanceAmount'])
                    ? (float) $actionPayload['suggestedAdvanceAmount']
                    : $fields['advanceAmount'];
                $this->services->persistFields($service, $household, $fields);
                $service->save();
                break;
            case 'save_message_draft':
                $undo['draftSaved'] = true;
                break;
            case 'bill_check':
            default:
                $undo['checklistDone'] = true;
                break;
        }

        $payload['undoState'] = $undo;
        $payload['approvedAction'] = ['kind' => $kind, 'label' => $action['label'] ?? ''];
        $this->persistTaskPayload($task, $household, $payload);
        $task->status = UtilityAgentTask::STATUS_APPROVED;
        $task->decided_by = $user->id;
        $task->decided_at = now();
        $task->snoozed_until = null;
        $task->save();

        $this->audit->record('utility_agent.task_approved', $user->id, $household->id, 'utility_agent_task', $task->id, [
            'task_type' => $task->type,
            'action_kind' => $kind,
        ]);

        return $this->formatTask($task->fresh(), $household);
    }

    public function dismiss(Household $household, User $user, int $taskId): array
    {
        $task = $this->findTask($household, $taskId);
        abort_unless(
            in_array($task->status, [UtilityAgentTask::STATUS_OPEN, UtilityAgentTask::STATUS_SNOOZED], true),
            422,
            'Ez a teendő már le van zárva.',
        );
        $task->status = UtilityAgentTask::STATUS_DISMISSED;
        $task->decided_by = $user->id;
        $task->decided_at = now();
        $task->save();
        $this->audit->record('utility_agent.task_dismissed', $user->id, $household->id, 'utility_agent_task', $task->id, [
            'task_type' => $task->type,
        ]);

        return $this->formatTask($task->fresh(), $household);
    }

    public function snooze(Household $household, User $user, int $taskId, string $until): array
    {
        $task = $this->findTask($household, $taskId);
        abort_unless(
            in_array($task->status, [UtilityAgentTask::STATUS_OPEN, UtilityAgentTask::STATUS_SNOOZED], true),
            422,
            'Ez a teendő már le van zárva.',
        );
        $task->status = UtilityAgentTask::STATUS_SNOOZED;
        $task->snoozed_until = CarbonImmutable::parse($until);
        $task->decided_by = $user->id;
        $task->decided_at = now();
        $task->save();
        $this->audit->record('utility_agent.task_snoozed', $user->id, $household->id, 'utility_agent_task', $task->id, [
            'task_type' => $task->type,
        ]);

        return $this->formatTask($task->fresh(), $household);
    }

    public function undo(Household $household, User $user, int $taskId): array
    {
        $task = $this->findTask($household, $taskId);
        abort_unless($task->status === UtilityAgentTask::STATUS_APPROVED, 422, 'Csak jóváhagyott teendő vonható vissza.');
        $payload = $this->taskPayload($task, $household);
        $undo = is_array($payload['undoState'] ?? null) ? $payload['undoState'] : [];

        switch ($undo['kind'] ?? null) {
            case 'create_reminder':
                if (! empty($undo['reminderId'])) {
                    UtilityAgentReminder::query()
                        ->where('household_id', $household->id)
                        ->whereKey((int) $undo['reminderId'])
                        ->delete();
                }
                break;
            case 'set_advance_suggestion':
                $service = $task->utility_service_id
                    ? UtilityServiceRecord::query()->where('household_id', $household->id)
                        ->find($task->utility_service_id)
                    : null;
                if ($service !== null) {
                    $fields = $this->services->fields($service, $household);
                    $fields['advanceAmount'] = $undo['previousAdvanceAmount'] ?? null;
                    $this->services->persistFields($service, $household, $fields);
                    $service->save();
                }
                break;
            default:
                // Draft/checklist approvals live only in the task
                // payload; reopening the task undoes them.
                break;
        }

        unset($payload['undoState'], $payload['approvedAction']);
        $this->persistTaskPayload($task, $household, $payload);
        $task->status = UtilityAgentTask::STATUS_OPEN;
        $task->decided_by = $user->id;
        $task->decided_at = now();
        $task->save();
        $this->audit->record('utility_agent.task_undone', $user->id, $household->id, 'utility_agent_task', $task->id, [
            'task_type' => $task->type,
        ]);

        return $this->formatTask($task->fresh(), $household);
    }

    private function findTask(Household $household, int $taskId): UtilityAgentTask
    {
        return UtilityAgentTask::query()
            ->where('household_id', $household->id)
            ->findOrFail($taskId);
    }

    private function taskPayload(UtilityAgentTask $task, Household $household): array
    {
        if (! $task->encrypted_payload) {
            return [];
        }
        try {
            $payload = $this->cipher->decrypt($household, $task->encrypted_payload);
        } catch (\Throwable) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }

    private function persistTaskPayload(UtilityAgentTask $task, Household $household, array $payload): void
    {
        $this->cipher->ensureCipherKey($household);
        $task->encrypted_payload = $this->cipher->encrypt($household, $payload);
    }

    /** Average share (0..1) of a partial member on their visible bills. */
    private function partialShare(Household $household, User $viewer, ?array $visibleBillIds): float
    {
        if ($visibleBillIds === null || $visibleBillIds === []) {
            return 0.0;
        }
        $percents = Utility::query()->whereIn('id', $visibleBillIds)->get()
            ->map(fn (Utility $bill) => $this->services->sharePercentFor($household, $bill, $viewer))
            ->filter(fn (float $percent) => $percent > 0);

        return $percents->isEmpty() ? 0.0 : $percents->avg() / 100;
    }

    // -----------------------------------------------------------------
    // Cron
    // -----------------------------------------------------------------

    /**
     * Maintenance-cron section: tariff source hash-check, task
     * generation for households with services, and a push only for
     * newly raised decision tasks (deduplicated per task). Runs on the
     * existing hourly maintenance endpoint — no new machine/scheduler.
     *
     * @return array<string, mixed> counters only
     */
    public function runCron(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('Europe/Budapest');
        $stats = [
            'status' => 'ok',
            'tariff_checked' => 0,
            'tariff_changed' => 0,
            'tariff_unavailable' => 0,
            'households' => 0,
            'tasks_created' => 0,
            'push_sent' => 0,
            'push_failed' => 0,
        ];
        if (! UtilityServiceManager::tablesReady()) {
            $stats['status'] = 'not_migrated';

            return $stats;
        }

        // No household uses utility services yet: nothing to check,
        // and no external source is contacted.
        if (UtilityServiceRecord::query()->doesntExist()) {
            return $stats;
        }

        $tariffCheck = $this->tariffs->checkSources();
        $stats['tariff_checked'] = $tariffCheck['checked'];
        $stats['tariff_changed'] = $tariffCheck['changed'];
        $stats['tariff_unavailable'] = $tariffCheck['unavailable'];

        $month = $now->format('Y-m');
        $householdIds = UtilityServiceRecord::query()->distinct()->pluck('household_id');
        foreach ($householdIds as $householdId) {
            $household = Household::query()->find($householdId);
            if ($household === null) {
                continue;
            }
            $stats['households']++;
            try {
                $analysis = $this->analyze($household, $month);
                $candidates = $analysis['taskCandidates'];

                // Changed tariff sources become review tasks for the
                // households using that service type.
                if ($tariffCheck['changedRuleIds'] !== []) {
                    $candidates = [...$candidates, ...$this->tariffChangeCandidates(
                        $household,
                        $month,
                        $tariffCheck['changedRuleIds'],
                    )];
                }

                $created = $this->syncTasks($household, $month, $candidates);
                $stats['tasks_created'] += count($created);
                if ($created !== []) {
                    [$sent, $failed] = $this->pushNewTasks($household, $created);
                    $stats['push_sent'] += $sent;
                    $stats['push_failed'] += $failed;
                }
            } catch (\Throwable $e) {
                $stats['status'] = 'partial';
                Log::warning('utility_agent.cron_household_failed', [
                    'household_id' => (int) $householdId,
                    'exception' => $e::class,
                ]);
            }
        }

        return $stats;
    }

    private function tariffChangeCandidates(Household $household, string $month, array $changedRuleIds): array
    {
        $candidates = [];
        $rules = UtilityTariffRule::query()->whereIn('id', $changedRuleIds)->get();
        $services = UtilityServiceRecord::query()->where('household_id', $household->id)->get();
        foreach ($rules as $rule) {
            foreach ($services->where('service_type', $rule->service_type) as $record) {
                $candidates[] = [
                    'serviceId' => $record->id,
                    'type' => 'tariff_change',
                    'fingerprint' => $this->fingerprint(
                        'tariff_change',
                        $record->id,
                        $month,
                        null,
                        'source-'.$rule->id.'-'.substr((string) $rule->source_hash, 0, 12),
                    ),
                    'title' => 'Változott egy díjszabás forrása',
                    'summary' => sprintf(
                        'A(z) %s forrás tartalma megváltozott (%s). A saját tarifádat nem írtam át; nézd át, érinti-e a szerződésedet.',
                        $rule->tariff_name,
                        $rule->source_name,
                    ),
                    'financialImpact' => null,
                    'confidence' => 0.8,
                    'source' => $rule->source_name,
                    'sourceDate' => $rule->last_checked_at?->format('Y-m-d'),
                    'preparedAction' => [
                        'kind' => 'bill_check',
                        'label' => 'Ellenőrzési lépés kipipálása',
                        'payload' => ['checklistItem' => 'Forrásváltozás összevetése a szerződéssel'],
                    ],
                ];
            }
        }

        return $candidates;
    }

    /**
     * One generic push per household for newly raised tasks. The
     * payload carries a count only — no names, amounts or other
     * household detail — and only editors with utilities push enabled
     * receive it (never partial/reader members).
     *
     * @param  UtilityAgentTask[]  $tasks
     * @return array{0:int, 1:int} [sent, failed]
     */
    private function pushNewTasks(Household $household, array $tasks): array
    {
        if (! $this->push->isConfigured()) {
            return [0, 0];
        }
        $recipients = User::query()
            ->where('household_id', $household->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user) => HouseholdRole::canEdit($user))
            ->filter(function (User $user) {
                $preferences = $this->push->preferencesFor($user);

                return ($preferences['enabled'] ?? false)
                    && ($preferences['utilities'] ?? false)
                    && $user->pushSubscriptions()->exists();
            });

        if ($recipients->isEmpty()) {
            return [0, 0];
        }

        $payload = new PushPayload(
            title: 'Összhang – rezsi teendő',
            body: count($tasks) === 1
                ? 'Egy új rezsi döntés vár rád az appban.'
                : count($tasks).' új rezsi döntés vár rád az appban.',
            url: '/utilities',
            tag: 'osszhang-utility-agent',
            data: ['type' => 'utility_agent_task'],
        );

        $sent = 0;
        $failed = 0;
        foreach ($recipients as $user) {
            try {
                $result = $this->pushSender->send($user, $payload);
                $sent += $result->sent;
                $failed += $result->failed;
            } catch (\Throwable) {
                $failed++;
            }
        }

        foreach ($tasks as $task) {
            $task->pushed_at = now();
            $task->save();
        }

        return [$sent, $failed];
    }

    private function lastBillValue(array $bills, string $field): ?float
    {
        for ($i = count($bills) - 1; $i >= 0; $i--) {
            if (($bills[$i][$field] ?? null) !== null) {
                return (float) $bills[$i][$field];
            }
        }

        return null;
    }

    private static function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? (float) $values[$middle]
            : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }

    private function num(float $value): string
    {
        return number_format($value, floor($value) === $value ? 0 : 2, ',', ' ');
    }
}
