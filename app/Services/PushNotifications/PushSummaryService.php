<?php

namespace App\Services\PushNotifications;

use App\Models\Debt;
use App\Models\Household;
use App\Models\InsurancePolicy;
use App\Models\Meter;
use App\Models\User;
use App\Models\Utility;
use App\Services\EncryptedRecordService;
use App\Support\AccessControl;
use Carbon\CarbonImmutable;

/**
 * Computes the daily-summary category counts for one user.
 *
 * Only counts leave this service — never amounts, names, or dates — so the
 * resulting notification is safe on a lock screen. A category counts only
 * when all of these hold:
 *  - the user left the category switched on in their push preferences,
 *  - the household module switch is on,
 *  - the user may access the module (role permission + tier/platform
 *    rules via AccessControl, with the household switch and permission
 *    re-checked explicitly so lifetime-admin/beta bypasses in
 *    AccessControl cannot leak a switched-off or unpermitted module).
 */
class PushSummaryService
{
    /** Category => household module id (identical names today). */
    private const MODULES = [
        'utilities' => 'utilities',
        'meters' => 'meters',
        'debts' => 'debts',
        'insurance' => 'insurance',
    ];

    private const LABELS = [
        'utilities' => 'Rezsi',
        'debts' => 'Tartozások',
        'insurance' => 'Biztosítások',
        'meters' => 'Közműórák',
    ];

    /** Body/priority order: money due first, meter readings last. */
    private const ORDER = ['utilities', 'debts', 'insurance', 'meters'];

    /** Debt statuses that mean "nothing more to pay". */
    private const CLOSED_DEBT_STATUSES = [
        'lezárt', 'kifizetve', 'fizetve', 'teljesítve', 'paid', 'closed', 'inactive',
    ];

    public function __construct(
        private readonly EncryptedRecordService $crypto,
    ) {}

    /**
     * @param  array{enabled: bool, utilities: bool, meters: bool, debts: bool, insurance: bool}  $preferences
     * @return array{utilities: int, meters: int, debts: int, insurance: int}
     */
    public function countsFor(User $user, array $preferences, CarbonImmutable $today): array
    {
        $counts = ['utilities' => 0, 'meters' => 0, 'debts' => 0, 'insurance' => 0];

        $household = $user->household;
        if (! $household instanceof Household || ! ($preferences['enabled'] ?? false)) {
            return $counts;
        }

        foreach (self::MODULES as $category => $module) {
            if (! ($preferences[$category] ?? false)) {
                continue;
            }
            if (! $this->canReceiveCategory($user, $household, $module)) {
                continue;
            }

            $counts[$category] = match ($category) {
                'utilities' => $this->countUtilities($household, $today),
                'meters' => $this->countMeters($household, $today),
                'debts' => $this->countDebts($user, $household, $today),
                'insurance' => $this->countInsurance($household, $today),
            };
        }

        return $counts;
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function hasAny(array $counts): bool
    {
        foreach ($counts as $count) {
            if ($count > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the generic Hungarian payload for a non-empty summary.
     * One affected category deep-links to its module; several go to the
     * dashboard.
     *
     * @param  array<string, int>  $counts
     */
    public function payloadFor(array $counts, CarbonImmutable $today): PushPayload
    {
        $parts = [];
        $active = [];
        foreach (self::ORDER as $category) {
            $count = (int) ($counts[$category] ?? 0);
            if ($count > 0) {
                $active[] = $category;
                $parts[] = self::LABELS[$category].': '.$count;
            }
        }

        $urls = (array) config('push_notifications.urls', []);
        $url = count($active) === 1
            ? (string) ($urls[$active[0]] ?? '/')
            : (string) ($urls['dashboard'] ?? '/');

        return new PushPayload(
            title: 'Összhang – napi emlékeztető',
            body: implode(' · ', $parts),
            url: $url,
            tag: 'osszhang-daily-'.$today->toDateString(),
            data: [
                'type' => 'daily_summary',
                'date' => $today->toDateString(),
                'categories' => array_filter($counts, fn ($count) => $count > 0),
            ],
        );
    }

    private function canReceiveCategory(User $user, Household $household, string $module): bool
    {
        if (! AccessControl::isHouseholdModuleEnabled($household, $module)) {
            return false;
        }

        $permitted = $user->role === 'admin'
            || in_array($module, $user->permissions ?? [], true);
        if (! $permitted) {
            return false;
        }

        return AccessControl::canAccessModule($user, $module);
    }

    /**
     * Unpaid bills due within the configured window, plus every overdue
     * unpaid bill. due_date/paid_date are plain columns (only the bill
     * type/amount live in the encrypted payload), so no decryption and
     * no amounts are involved.
     */
    private function countUtilities(Household $household, CarbonImmutable $today): int
    {
        $withinDays = max(0, (int) config('push_notifications.utilities_due_within_days', 3));
        $horizon = $today->addDays($withinDays)->toDateString();

        return Utility::query()
            ->where('household_id', $household->id)
            ->whereNull('paid_date')
            ->whereDate('due_date', '<=', $horizon)
            ->count();
    }

    /**
     * Meters without a reading in the current month, once the household's
     * reading-reminder day has arrived. A reminder day of 0 disables the
     * reminder (the settings UI allows 0–28).
     */
    private function countMeters(Household $household, CarbonImmutable $today): int
    {
        $settings = $household->resolvedMetersSettings();
        $reminderDay = (int) ($settings['reading_reminder_day'] ?? 5);
        if ($reminderDay <= 0 || $today->day < $reminderDay) {
            return 0;
        }

        return Meter::query()
            ->where('household_id', $household->id)
            ->whereDoesntHave('readings', function ($query) use ($today) {
                $query->where('year', $today->year)->where('month', $today->month);
            })
            ->count();
    }

    /**
     * Active debts whose next due day falls within the household's
     * reminder window. due_day/status/amounts may live only in the
     * encrypted payload (the columns are masked placeholders), so they
     * are resolved through EncryptedRecordService. Debts in a private
     * wallet the user cannot access are excluded via accessibleTo().
     * A month already marked paid (paid_installment_months) is skipped.
     */
    private function countDebts(User $user, Household $household, CarbonImmutable $today): int
    {
        $settings = $household->resolvedDebtsSettings();
        $reminderDays = max(0, (int) ($settings['reminder_days_before'] ?? 3));

        $debts = Debt::query()->accessibleTo($user)->get();

        $count = 0;
        foreach ($debts as $debt) {
            $resolved = $this->crypto->debtResolved($debt, $household);

            $status = mb_strtolower(trim((string) ($resolved['status'] ?? '')));
            if (in_array($status, self::CLOSED_DEBT_STATUSES, true)) {
                continue;
            }

            $target = (float) ($resolved['target_amount'] ?? 0);
            $paid = (float) ($resolved['paid_amount'] ?? 0);
            if ($target > 0 && $paid >= $target) {
                continue;
            }

            $dueDay = isset($resolved['due_day']) ? (int) $resolved['due_day'] : null;
            if ($dueDay === null || $dueDay < 1 || $dueDay > 31) {
                continue;
            }

            $nextDue = $this->nextDueDate($today, $dueDay);
            if ($today->diffInDays($nextDue) > $reminderDays) {
                continue;
            }

            $paidMonths = $resolved['paid_installment_months'] ?? [];
            if (is_array($paidMonths) && in_array($nextDue->format('Y-m'), $paidMonths, true)) {
                continue;
            }

            $count++;
        }

        return $count;
    }

    /**
     * Active policies whose renewal or coverage end falls within the
     * household's reminder window — mirroring
     * InsurancePolicyService::buildUpcomingReminders (a policy whose
     * coverage already ended is excluded; a past renewal date still
     * counts until it is updated). Each policy counts once even when
     * both dates are in the window.
     */
    private function countInsurance(Household $household, CarbonImmutable $today): int
    {
        $settings = $household->resolvedInsuranceSettings();
        $reminderDays = max(1, (int) ($settings['reminder_days_before'] ?? 30));
        $horizon = $today->addDays($reminderDays);

        $policies = InsurancePolicy::query()
            ->where('household_id', $household->id)
            ->where('is_active', true)
            ->get(['id', 'renewal_date', 'covered_until']);

        $count = 0;
        foreach ($policies as $policy) {
            $coveredUntil = $policy->covered_until
                ? CarbonImmutable::parse($policy->covered_until->toDateString())
                : null;
            if ($coveredUntil !== null && $coveredUntil->lt($today)) {
                continue;
            }

            $renewal = $policy->renewal_date
                ? CarbonImmutable::parse($policy->renewal_date->toDateString())
                : null;

            if (($renewal !== null && $renewal->lte($horizon))
                || ($coveredUntil !== null && $coveredUntil->lte($horizon))) {
                $count++;
            }
        }

        return $count;
    }

    private function nextDueDate(CarbonImmutable $today, int $dueDay): CarbonImmutable
    {
        foreach ([0, 1] as $monthOffset) {
            $month = $today->startOfMonth()->addMonthsNoOverflow($monthOffset);
            $candidate = $month->day(min($dueDay, $month->daysInMonth));
            if ($candidate->gte($today)) {
                return $candidate;
            }
        }

        // Unreachable: next month's candidate is always >= today.
        return $today;
    }
}
