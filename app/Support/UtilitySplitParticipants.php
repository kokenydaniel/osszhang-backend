<?php

namespace App\Support;

use App\Models\Household;
use App\Models\User;

/**
 * Multi-participant utility split lists.
 *
 * Household default participants live in
 * utilities_settings.split_participants as [{user_id, percent}] and each
 * bill snapshots its own list in the encrypted payload as
 * [{userId, percent}]. Either way the percents sum to exactly 100.
 * The legacy two-side fields (utility_split_partner_id +
 * partner_share_percent) stay in sync for older clients and history.
 */
class UtilitySplitParticipants
{
    /**
     * Normalize a stored household list. Anything that is not a valid
     * list of at least two participants summing to 100 counts as unset
     * (empty), so the derived default can take over.
     *
     * @return array<int, array{user_id: int, percent: int|float}>
     */
    public static function normalizeStored(mixed $value): array
    {
        $list = self::normalizeList($value, 'user_id');

        return count($list) >= 2 && self::sumsTo100($list) ? $list : [];
    }

    /**
     * Normalize a bill snapshot list. A single participant at 100% is a
     * valid bill list; anything invalid counts as "no snapshot" (null),
     * which keeps the legacy two-side calculation for that bill.
     *
     * @return ?array<int, array{userId: int, percent: int|float}>
     */
    public static function normalizeBill(mixed $value): ?array
    {
        $list = self::normalizeList($value, 'userId');

        return $list !== [] && self::sumsTo100($list) ? $list : null;
    }

    /**
     * Validate an incoming participant list against household members.
     * Both key spellings (user_id / userId) are accepted; the result is
     * always in the requested key format.
     *
     * @param  array<int, int>  $memberIds
     * @return array{participants: ?array, error: ?string}
     */
    public static function validate(mixed $value, array $memberIds, int $minCount, string $key = 'user_id'): array
    {
        if (! is_array($value)) {
            return ['participants' => null, 'error' => 'A résztvevők listája érvénytelen.'];
        }

        $list = [];
        $seen = [];
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                return ['participants' => null, 'error' => 'A résztvevők listája érvénytelen.'];
            }
            $userId = $entry['user_id'] ?? $entry['userId'] ?? null;
            $percent = $entry['percent'] ?? null;
            if (! is_numeric($userId) || (int) $userId <= 0
                || ! is_numeric($percent) || (float) $percent < 0 || (float) $percent > 100) {
                return ['participants' => null, 'error' => 'Minden résztvevőhöz tag és 0–100 közötti százalék kell.'];
            }
            $userId = (int) $userId;
            if (isset($seen[$userId])) {
                return ['participants' => null, 'error' => 'Ugyanaz a tag csak egyszer szerepelhet a résztvevők között.'];
            }
            if (! in_array($userId, $memberIds, true)) {
                return ['participants' => null, 'error' => 'Csak a háztartás tagjai szerepelhetnek a résztvevők között.'];
            }
            $seen[$userId] = true;
            $list[] = [$key => $userId, 'percent' => self::percent((float) $percent)];
        }

        if (count($list) < $minCount) {
            return ['participants' => null, 'error' => $minCount >= 2
                ? 'Legalább két résztvevő kell a rezsi megosztáshoz.'
                : 'Legalább egy résztvevő kell.'];
        }

        if (! self::sumsTo100($list)) {
            return ['participants' => null, 'error' => 'A résztvevők százalékainak összege pontosan 100 kell legyen.'];
        }

        return ['participants' => $list, 'error' => null];
    }

    /**
     * Effective household default participants: the stored list when
     * present, otherwise derived from the legacy partner setup as two
     * people — the household side represented by the default payer (or
     * the first non-partner member) with the remainder percent, and the
     * partner with partner_share_percent — so the existing two-side
     * math is preserved exactly. No partner means no participants.
     *
     * @param  array<string, mixed>  $settings  resolved utilities settings
     * @return array<int, array{user_id: int, percent: int|float}>
     */
    public static function resolveForHousehold(Household $household, array $settings): array
    {
        $stored = self::normalizeStored($settings['split_participants'] ?? null);
        if ($stored !== []) {
            return $stored;
        }

        $partnerId = $household->utility_split_partner_id !== null
            ? (int) $household->utility_split_partner_id
            : null;
        if ($partnerId === null) {
            return [];
        }

        $memberIds = User::query()
            ->where('household_id', $household->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $defaultPayerId = isset($settings['default_payer_user_id'])
            ? (int) $settings['default_payer_user_id']
            : null;
        $householdSideId = $defaultPayerId !== null
            && $defaultPayerId !== $partnerId
            && in_array($defaultPayerId, $memberIds, true)
            ? $defaultPayerId
            : collect($memberIds)->first(fn (int $id) => $id !== $partnerId);

        if ($householdSideId === null) {
            return [];
        }

        $partnerPercent = UtilitySplit::normalizePartnerSharePercent(
            $settings['partner_share_percent'] ?? null,
        );

        return [
            ['user_id' => (int) $householdSideId, 'percent' => self::percent(100 - (float) $partnerPercent)],
            ['user_id' => $partnerId, 'percent' => $partnerPercent],
        ];
    }

    /** @param array<int, array{user_id: int, percent: int|float}> $participants */
    public static function toBillFormat(array $participants): array
    {
        return array_map(
            fn (array $p) => ['userId' => (int) $p['user_id'], 'percent' => $p['percent']],
            $participants,
        );
    }

    /** @param array<int, array{userId: int, percent: int|float}> $participants */
    public static function fromBillFormat(array $participants): array
    {
        return array_map(
            fn (array $p) => ['user_id' => (int) $p['userId'], 'percent' => $p['percent']],
            $participants,
        );
    }

    public static function percentFor(array $participants, ?int $userId, string $key = 'user_id'): int|float|null
    {
        if ($userId === null) {
            return null;
        }

        foreach ($participants as $participant) {
            if ((int) ($participant[$key] ?? 0) === $userId) {
                return $participant['percent'];
            }
        }

        return null;
    }

    public static function contains(array $participants, ?int $userId, string $key = 'user_id'): bool
    {
        return self::percentFor($participants, $userId, $key) !== null;
    }

    /**
     * Append a participant with the given percent, scaling the existing
     * participants proportionally so the list still sums to 100. A
     * participant already on the list is left untouched.
     */
    public static function appendWithPercent(array $participants, int $userId, int|float $percent, string $key = 'user_id'): array
    {
        if (self::contains($participants, $userId, $key)) {
            return $participants;
        }

        $percent = self::percent(max(0.0, min(100.0, (float) $percent)));
        $scaled = self::renormalize($participants, 100 - (float) $percent, $key);
        $scaled[] = [$key => $userId, 'percent' => $percent];

        return $scaled;
    }

    /**
     * Set one participant's percent and scale the others proportionally
     * to the remainder, keeping the sum at exactly 100.
     */
    public static function withParticipantPercent(array $participants, int $userId, int|float $percent, string $key = 'user_id'): array
    {
        if (! self::contains($participants, $userId, $key)) {
            return $participants;
        }

        if (count($participants) === 1) {
            return [[$key => $userId, 'percent' => 100]];
        }

        $percent = self::percent(max(0.0, min(100.0, (float) $percent)));
        $others = array_values(array_filter(
            $participants,
            fn (array $p) => (int) $p[$key] !== $userId,
        ));
        $scaledOthers = self::renormalize($others, 100 - (float) $percent, $key);
        $scaledById = [];
        foreach ($scaledOthers as $other) {
            $scaledById[(int) $other[$key]] = $other['percent'];
        }

        return array_map(
            fn (array $p) => (int) $p[$key] === $userId
                ? [$key => $userId, 'percent' => $percent]
                : [$key => (int) $p[$key], 'percent' => $scaledById[(int) $p[$key]]],
            $participants,
        );
    }

    /**
     * Scale percents proportionally to the target sum (equal split when
     * every percent is zero), fixing rounding on the largest entry so
     * the result sums to the target exactly.
     */
    public static function renormalize(array $participants, float $targetSum = 100.0, string $key = 'user_id'): array
    {
        $participants = array_values($participants);
        if ($participants === []) {
            return [];
        }

        $targetSum = round(max(0.0, $targetSum), 2);
        $currentSum = array_sum(array_map(fn (array $p) => (float) $p['percent'], $participants));

        $result = [];
        foreach ($participants as $participant) {
            $share = $currentSum > 0
                ? (float) $participant['percent'] / $currentSum
                : 1 / count($participants);
            $result[] = [
                $key => (int) $participant[$key],
                'percent' => self::percent($share * $targetSum),
            ];
        }

        $diff = round($targetSum - array_sum(array_map(fn (array $p) => (float) $p['percent'], $result)), 2);
        if ($diff != 0.0) {
            $largest = 0;
            foreach ($result as $index => $entry) {
                if ((float) $entry['percent'] > (float) $result[$largest]['percent']) {
                    $largest = $index;
                }
            }
            $result[$largest]['percent'] = self::percent((float) $result[$largest]['percent'] + $diff);
        }

        return $result;
    }

    /**
     * When a partial member becomes the utility-split partner and a
     * participant list is stored without them, add them with the
     * household partner percent and scale the rest. Without a stored
     * list the derived default already covers them.
     */
    public static function ensurePartialParticipant(Household $household, User $partial): void
    {
        $settings = UtilitiesSettings::resolve($household->utilities_settings);
        $stored = self::normalizeStored($settings['split_participants'] ?? null);
        if ($stored === [] || self::contains($stored, (int) $partial->id)) {
            return;
        }

        $settings['split_participants'] = self::appendWithPercent(
            $stored,
            (int) $partial->id,
            $household->utilityPartnerSharePercent(),
        );
        $household->update(['utilities_settings' => $settings]);
    }

    /** Drop a removed member from the stored list, rescaling the rest. */
    public static function removeParticipant(Household $household, int $userId): void
    {
        $settings = UtilitiesSettings::resolve($household->utilities_settings);
        $stored = self::normalizeStored($settings['split_participants'] ?? null);
        if ($stored === [] || ! self::contains($stored, $userId)) {
            return;
        }

        $remaining = array_values(array_filter(
            $stored,
            fn (array $p) => (int) $p['user_id'] !== $userId,
        ));
        $settings['split_participants'] = count($remaining) >= 2
            ? self::renormalize($remaining)
            : [];
        $household->update(['utilities_settings' => $settings]);
    }

    /** Whole percentages come back as int so the API shows 50, not 50.0. */
    public static function percent(float $value): int|float
    {
        $rounded = round($value, 2);

        return floor($rounded) === $rounded ? (int) $rounded : $rounded;
    }

    /** @return array<int, array<string, int|float>> */
    private static function normalizeList(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            return [];
        }

        $list = [];
        $seen = [];
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                return [];
            }
            $userId = $entry['user_id'] ?? $entry['userId'] ?? null;
            $percent = $entry['percent'] ?? null;
            if (! is_numeric($userId) || (int) $userId <= 0
                || ! is_numeric($percent) || (float) $percent < 0 || (float) $percent > 100) {
                return [];
            }
            $userId = (int) $userId;
            if (isset($seen[$userId])) {
                return [];
            }
            $seen[$userId] = true;
            $list[] = [$key => $userId, 'percent' => self::percent((float) $percent)];
        }

        return $list;
    }

    private static function sumsTo100(array $list): bool
    {
        return round(array_sum(array_map(fn (array $p) => (float) $p['percent'], $list)), 2) === 100.0;
    }
}
