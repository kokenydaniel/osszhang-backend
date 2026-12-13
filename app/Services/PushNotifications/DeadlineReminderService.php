<?php

namespace App\Services\PushNotifications;

use App\Models\Household;
use App\Models\Meter;
use App\Models\PushNotificationDelivery;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Services\EncryptedRecordService;
use App\Services\TransactionSensitiveData;
use App\Support\AccessControl;
use Carbon\CarbonImmutable;

/**
 * Exact-date deadline reminders for budget expenses, utility bills and
 * meter readings.
 *
 * Each timing bucket is a separate notification. Item names and amounts
 * are included at the user's request, but delivery bookkeeping stores
 * category counts only.
 */
class DeadlineReminderService
{
    public const BUCKET_UPCOMING = 'upcoming_3';

    public const BUCKET_DUE_TODAY = 'due_today';

    public const BUCKET_OVERDUE = 'overdue_1';

    private const TITLES = [
        self::BUCKET_UPCOMING => 'Összhang – 3 nap múlva esedékes',
        self::BUCKET_DUE_TODAY => 'Összhang – ma esedékes',
        self::BUCKET_OVERDUE => 'Összhang – lejárt határidő',
    ];

    private const DELIVERY_TYPES = [
        self::BUCKET_UPCOMING => PushNotificationDelivery::TYPE_DEADLINE_UPCOMING_3,
        self::BUCKET_DUE_TODAY => PushNotificationDelivery::TYPE_DEADLINE_DUE_TODAY,
        self::BUCKET_OVERDUE => PushNotificationDelivery::TYPE_DEADLINE_OVERDUE_1,
    ];

    private const CATEGORIES = ['budget', 'utilities', 'meters'];

    public function __construct(
        private readonly EncryptedRecordService $crypto,
        private readonly TransactionSensitiveData $transactionData,
    ) {}

    /**
     * @param  array<string, bool>  $preferences
     * @return array<string, array{
     *     bucket: string,
     *     delivery_type: string,
     *     deadline_date: string,
     *     counts: array{budget: int, utilities: int, meters: int},
     *     items: array<int, array{category: string, text: string}>,
     *     payload: PushPayload
     * }>
     */
    public function remindersFor(User $user, array $preferences, CarbonImmutable $today): array
    {
        $household = $user->household;
        if (! $household instanceof Household || ! ($preferences['enabled'] ?? false)) {
            return [];
        }

        $daysBefore = max(0, (int) config('push_notifications.deadline_days_before', 3));
        $overdueDays = max(0, (int) config('push_notifications.deadline_overdue_days_after', 1));
        $deadlines = [
            self::BUCKET_UPCOMING => $today->addDays($daysBefore),
            self::BUCKET_DUE_TODAY => $today,
            self::BUCKET_OVERDUE => $today->subDays($overdueDays),
        ];

        $reminders = [];
        foreach ($deadlines as $bucket => $deadline) {
            $items = [];
            $counts = ['budget' => 0, 'utilities' => 0, 'meters' => 0];

            foreach (self::CATEGORIES as $category) {
                if (! ($preferences[$category] ?? false)
                    || ! $this->canReceiveCategory($user, $household, $category)) {
                    continue;
                }

                $categoryItems = match ($category) {
                    'budget' => $this->budgetItems($user, $household, $deadline),
                    'utilities' => $this->utilityItems($household, $deadline),
                    'meters' => $this->meterItems($household, $deadline),
                };
                $counts[$category] = count($categoryItems);
                array_push($items, ...$categoryItems);
            }

            if ($items === []) {
                continue;
            }

            $reminders[$bucket] = [
                'bucket' => $bucket,
                'delivery_type' => self::DELIVERY_TYPES[$bucket],
                'deadline_date' => $deadline->toDateString(),
                'counts' => $counts,
                'items' => $items,
                'payload' => $this->payloadFor($bucket, $items, $counts, $today, $deadline),
            ];
        }

        return $reminders;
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

    /** @return array<int, array{category: string, text: string}> */
    private function budgetItems(User $user, Household $household, CarbonImmutable $deadline): array
    {
        $transactions = Transaction::query()
            ->accessibleTo($user)
            ->where('type', 'expense')
            ->whereNull('paid_date')
            ->whereDate('due_date', $deadline->toDateString())
            ->orderBy('id')
            ->get();

        $items = [];
        foreach ($transactions as $transaction) {
            $resolved = $this->transactionData->resolve($transaction, $household);
            $name = $this->cleanName($resolved['description'] ?? null)
                ?? $this->cleanName($resolved['category'] ?? null)
                ?? 'Költségvetési tétel';
            $amount = $this->formatAmount(
                $resolved['amount'] ?? null,
                (string) ($transaction->currency ?? 'HUF'),
            );

            $items[] = [
                'category' => 'budget',
                'text' => $amount === null ? $name : $name.': '.$amount,
            ];
        }

        return $items;
    }

    /** @return array<int, array{category: string, text: string}> */
    private function utilityItems(Household $household, CarbonImmutable $deadline): array
    {
        $utilities = Utility::query()
            ->where('household_id', $household->id)
            ->whereNull('paid_date')
            ->whereDate('due_date', $deadline->toDateString())
            ->orderBy('id')
            ->get();

        $items = [];
        foreach ($utilities as $utility) {
            $resolved = $this->crypto->utilityResolved($utility, $household);
            $name = $this->cleanName($resolved['type'] ?? null) ?? 'Rezsiszámla';
            $amount = $this->formatAmount($resolved['total'] ?? null, 'HUF');

            $items[] = [
                'category' => 'utilities',
                'text' => $amount === null ? $name : $name.': '.$amount,
            ];
        }

        return $items;
    }

    /** @return array<int, array{category: string, text: string}> */
    private function meterItems(Household $household, CarbonImmutable $deadline): array
    {
        $settings = $household->resolvedMetersSettings();
        $reminderDay = (int) ($settings['reading_reminder_day'] ?? 5);
        if ($reminderDay <= 0 || $deadline->day !== $reminderDay) {
            return [];
        }

        $meters = Meter::query()
            ->where('household_id', $household->id)
            ->whereDoesntHave('readings', function ($query) use ($deadline) {
                $query->where('year', $deadline->year)
                    ->where('month', $deadline->month);
            })
            ->orderBy('id')
            ->get();

        $items = [];
        foreach ($meters as $meter) {
            $resolved = $this->crypto->meterResolved($meter, $household);
            $name = $this->cleanName($resolved['name'] ?? null) ?? 'Közműóra';
            if (! str_ends_with(mb_strtolower($name), 'leolvasása')) {
                $name .= ' leolvasása';
            }

            $items[] = ['category' => 'meters', 'text' => $name];
        }

        return $items;
    }

    /**
     * @param  array<int, array{category: string, text: string}>  $items
     * @param  array{budget: int, utilities: int, meters: int}  $counts
     */
    private function payloadFor(
        string $bucket,
        array $items,
        array $counts,
        CarbonImmutable $today,
        CarbonImmutable $deadline,
    ): PushPayload {
        $visible = array_map(
            fn (array $item): string => $item['text'],
            array_slice($items, 0, 2),
        );
        $remaining = count($items) - count($visible);
        if ($remaining > 0) {
            $visible[] = 'további '.$remaining.' tétel';
        }

        $active = array_keys(array_filter($counts, fn (int $count): bool => $count > 0));
        $urls = (array) config('push_notifications.urls', []);
        $url = count($active) === 1
            ? (string) ($urls[$active[0]] ?? '/')
            : (string) ($urls['dashboard'] ?? '/');

        return new PushPayload(
            title: self::TITLES[$bucket],
            body: implode(' · ', $visible),
            url: $url,
            tag: 'osszhang-deadline-'.$bucket.'-'.$today->toDateString(),
            data: [
                'type' => 'deadline_reminder',
                'bucket' => $bucket,
                'date' => $today->toDateString(),
                'deadline_date' => $deadline->toDateString(),
                'categories' => array_filter($counts, fn (int $count): bool => $count > 0),
            ],
        );
    }

    private function cleanName(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($name === '' || $name === '—' || $name === '-') {
            return null;
        }

        return $name;
    }

    private function formatAmount(mixed $value, string $currency): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $amount = abs((float) $value);
        if ($amount <= 0) {
            return null;
        }

        $rounded = round($amount, 2);
        $decimals = abs($rounded - round($rounded)) < 0.000001 ? 0 : 2;
        $formatted = number_format($rounded, $decimals, ',', ' ');
        if ($decimals === 2) {
            $formatted = rtrim(rtrim($formatted, '0'), ',');
        }

        return match (strtoupper(trim($currency))) {
            'HUF', '' => $formatted.' Ft',
            'EUR' => $formatted.' €',
            'USD' => '$'.$formatted,
            default => $formatted.' '.strtoupper(trim($currency)),
        };
    }
}
