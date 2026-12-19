<?php

namespace App\Support;

use App\Models\Household;
use App\Models\User;

/**
 * Multi-participant utility split lists.
 *
 * A participant is either a person or a group of household members
 * who settle as one (e.g. two people on a shared budget). Household
 * default participants live in utilities_settings.split_participants
 * as [{user_id, percent}] / [{id, name, member_user_ids, percent}]
 * and each bill snapshots its own list in the encrypted payload as
 * [{userId, percent}] / [{id, name, memberUserIds, percent}]. Either
 * way the percents sum to exactly 100, a member belongs to at most
 * one participant, and a partial-role member is always a standalone
 * person participant, never a group member. The legacy two-side
 * fields (utility_split_partner_id + partner_share_percent) stay in
 * sync for older clients and history; the partner is always a
 * standalone person participant when one exists.
 */
class UtilitySplitParticipants
{
    /**
     * Normalize a stored household list. Anything that is not a valid
     * list of at least two participants summing to 100 counts as unset
     * (empty), so the derived default can take over.
     *
     * @return array<int, array<string, mixed>>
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
     * @return ?array<int, array<string, mixed>>
     */
    public static function normalizeBill(mixed $value): ?array
    {
        $list = self::normalizeList($value, 'userId');

        return $list !== [] && self::sumsTo100($list) ? $list : null;
    }

    /**
     * Normalize a private-cost group bearer snapshot
     * ({id, name, memberUserIds}); anything invalid counts as unset.
     *
     * @return ?array{id: string, name: string, memberUserIds: array<int, int>}
     */
    public static function normalizePrivateOwnerParticipant(mixed $value): ?array
    {
        $group = self::parseGroup($value);
        if ($group === null) {
            return null;
        }

        return [
            'id' => $group['id'],
            'name' => $group['name'],
            'memberUserIds' => $group['member_ids'],
        ];
    }

    /**
     * Canonicalize a bill snapshot against the configured default
     * participants, which are the single source of who takes part.
     * A snapshot person who now belongs to a configured group (for
     * example a bill recorded before the group existed, or a private
     * cost snapshotted as that person at 100%) is borne by the group,
     * never by a separate participant row for the group member; a
     * snapshot group overlapping a configured group becomes that
     * configured group (current id, name and members). Entries that
     * map onto the same participant merge, percents summed. A person
     * or group with no configured counterpart stays as snapshotted —
     * an explicit per-bill participant configured separately then.
     * The result is in bill snapshot format.
     *
     * @param  ?array<int, array<string, mixed>>  $snapshot  normalized bill list
     * @param  array<int, array<string, mixed>>  $defaults  configured participants (stored format)
     * @return ?array<int, array<string, mixed>>
     */
    public static function canonicalizeBillParticipants(?array $snapshot, array $defaults): ?array
    {
        if ($snapshot === null || $defaults === []) {
            return $snapshot;
        }

        $result = [];
        $indexById = [];
        foreach ($snapshot as $entry) {
            $mapped = self::canonicalEntry($entry, $defaults);
            $id = self::participantId($mapped);
            if (isset($indexById[$id])) {
                $index = $indexById[$id];
                $result[$index]['percent'] = self::percent(
                    (float) $result[$index]['percent'] + (float) $mapped['percent'],
                );
                continue;
            }
            $indexById[$id] = count($result);
            $result[] = $mapped;
        }

        return $result;
    }

    /**
     * Canonicalize a private-cost group bearer snapshot against the
     * configured participants: a group overlapping a configured group
     * becomes that configured group, so the private cost is borne by
     * the one configured participant.
     *
     * @param  ?array{id: string, name: string, memberUserIds: array<int, int>}  $group
     * @param  array<int, array<string, mixed>>  $defaults  configured participants (stored format)
     * @return ?array{id: string, name: string, memberUserIds: array<int, int>}
     */
    public static function canonicalizePrivateOwnerParticipant(?array $group, array $defaults): ?array
    {
        if ($group === null || $defaults === []) {
            return $group;
        }

        $configured = self::configuredGroupOverlapping($defaults, $group['memberUserIds']);
        if ($configured === null) {
            return $group;
        }

        return [
            'id' => (string) $configured['id'],
            'name' => (string) $configured['name'],
            'memberUserIds' => self::memberIdsOf($configured),
        ];
    }

    /** One snapshot entry mapped onto the configured participants. */
    private static function canonicalEntry(array $entry, array $defaults): array
    {
        if (self::isGroup($entry)) {
            $configured = self::configuredGroupOverlapping($defaults, self::memberIdsOf($entry));
            if ($configured !== null) {
                $mapped = self::convertEntry($configured, 'userId');
                $mapped['percent'] = $entry['percent'];

                return $mapped;
            }

            return self::convertEntry($entry, 'userId');
        }

        $userId = (int) ($entry['user_id'] ?? $entry['userId'] ?? 0);
        $configured = self::entryForMember($defaults, $userId);
        if ($configured !== null && self::isGroup($configured)) {
            $mapped = self::convertEntry($configured, 'userId');
            $mapped['percent'] = $entry['percent'];

            return $mapped;
        }

        return ['userId' => $userId, 'percent' => $entry['percent']];
    }

    /**
     * The configured group sharing a member with the given member ids,
     * if any.
     *
     * @param  array<int, array<string, mixed>>  $defaults
     * @param  array<int, int>  $memberIds
     * @return ?array<string, mixed>
     */
    private static function configuredGroupOverlapping(array $defaults, array $memberIds): ?array
    {
        foreach ($defaults as $participant) {
            if (self::isGroup($participant)
                && array_intersect($memberIds, self::memberIdsOf($participant)) !== []) {
                return $participant;
            }
        }

        return null;
    }

    /**
     * Validate an incoming participant list against household members.
     * Both key spellings (user_id / userId, member_user_ids /
     * memberUserIds) are accepted; the result is always in the
     * requested key format.
     *
     * @param  array<int, int>  $memberIds
     * @param  array<int, int>  $partialIds  partial-role members, who may
     *                                       not be group members
     * @return array{participants: ?array, error: ?string}
     */
    public static function validate(
        mixed $value,
        array $memberIds,
        int $minCount,
        string $key = 'user_id',
        array $partialIds = [],
    ): array {
        if (! is_array($value)) {
            return ['participants' => null, 'error' => 'A résztvevők listája érvénytelen.'];
        }

        $list = [];
        $seenMembers = [];
        $seenParticipantIds = [];
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                return ['participants' => null, 'error' => 'A résztvevők listája érvénytelen.'];
            }
            $percent = $entry['percent'] ?? null;
            if (! is_numeric($percent) || (float) $percent < 0 || (float) $percent > 100) {
                return ['participants' => null, 'error' => 'Minden résztvevőhöz 0–100 közötti százalék kell.'];
            }

            if (self::looksLikeGroup($entry)) {
                $group = self::parseGroup($entry);
                if ($group === null) {
                    return ['participants' => null, 'error' => self::groupError($entry)];
                }
                if (isset($seenParticipantIds[$group['id']])) {
                    return ['participants' => null, 'error' => 'Ugyanaz a csoport csak egyszer szerepelhet a résztvevők között.'];
                }
                foreach ($group['member_ids'] as $memberId) {
                    if (! in_array($memberId, $memberIds, true)) {
                        return ['participants' => null, 'error' => 'Csak a háztartás tagjai szerepelhetnek a résztvevők között.'];
                    }
                    if (in_array($memberId, $partialIds, true)) {
                        return ['participants' => null, 'error' => 'A részleges tag nem lehet csoport tagja, csak saját résztvevőként szerepelhet.'];
                    }
                    if (isset($seenMembers[$memberId])) {
                        return ['participants' => null, 'error' => 'Ugyanaz a tag csak egyszer szerepelhet a résztvevők között: vagy saját résztvevőként, vagy egy csoport tagjaként.'];
                    }
                    $seenMembers[$memberId] = true;
                }
                $seenParticipantIds[$group['id']] = true;
                $list[] = self::groupEntry($group, self::percent((float) $percent), $key);

                continue;
            }

            $userId = $entry['user_id'] ?? $entry['userId'] ?? null;
            if (! is_numeric($userId) || (int) $userId <= 0) {
                return ['participants' => null, 'error' => 'Minden résztvevőhöz tag és 0–100 közötti százalék kell.'];
            }
            $userId = (int) $userId;
            if (isset($seenMembers[$userId])) {
                return ['participants' => null, 'error' => 'Ugyanaz a tag csak egyszer szerepelhet a résztvevők között: vagy saját résztvevőként, vagy egy csoport tagjaként.'];
            }
            if (! in_array($userId, $memberIds, true)) {
                return ['participants' => null, 'error' => 'Csak a háztartás tagjai szerepelhetnek a résztvevők között.'];
            }
            $seenMembers[$userId] = true;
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
     * Validate an incoming private-cost group bearer against household
     * members. The result is the bill snapshot form.
     *
     * @param  array<int, int>  $memberIds
     * @param  array<int, int>  $partialIds
     * @return array{participant: ?array, error: ?string}
     */
    public static function validatePrivateOwnerParticipant(
        mixed $value,
        array $memberIds,
        array $partialIds = [],
    ): array {
        $group = self::parseGroup($value);
        if ($group === null) {
            return ['participant' => null, 'error' => self::groupError(is_array($value) ? $value : [])];
        }
        foreach ($group['member_ids'] as $memberId) {
            if (! in_array($memberId, $memberIds, true)) {
                return ['participant' => null, 'error' => 'Csak a háztartás tagjai szerepelhetnek a résztvevők között.'];
            }
            if (in_array($memberId, $partialIds, true)) {
                return ['participant' => null, 'error' => 'A részleges tag nem lehet csoport tagja, csak saját résztvevőként szerepelhet.'];
            }
        }

        return [
            'participant' => [
                'id' => $group['id'],
                'name' => $group['name'],
                'memberUserIds' => $group['member_ids'],
            ],
            'error' => null,
        ];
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
     * @return array<int, array<string, mixed>>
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

    public static function isGroup(array $entry): bool
    {
        return self::looksLikeGroup($entry);
    }

    /** Stable participant id: 'u<userId>' for a person, the group id. */
    public static function participantId(array $entry): string
    {
        if (self::looksLikeGroup($entry)) {
            return (string) ($entry['id'] ?? '');
        }

        return 'u'.(int) ($entry['user_id'] ?? $entry['userId'] ?? 0);
    }

    /** @return array<int, int> member user ids of a person or group entry */
    public static function memberIdsOf(array $entry): array
    {
        if (self::looksLikeGroup($entry)) {
            $ids = $entry['member_user_ids'] ?? $entry['memberUserIds'] ?? [];

            return is_array($ids)
                ? array_values(array_map(fn ($id) => (int) $id, $ids))
                : [];
        }
        $userId = (int) ($entry['user_id'] ?? $entry['userId'] ?? 0);

        return $userId > 0 ? [$userId] : [];
    }

    /** The participant (person or group) a member belongs to, if any. */
    public static function entryForMember(array $participants, ?int $userId): ?array
    {
        if ($userId === null) {
            return null;
        }
        foreach ($participants as $participant) {
            if (in_array($userId, self::memberIdsOf($participant), true)) {
                return $participant;
            }
        }

        return null;
    }

    public static function containsMember(array $participants, ?int $userId): bool
    {
        return self::entryForMember($participants, $userId) !== null;
    }

    /** @return array<int, int> user ids of the standalone person participants */
    public static function standaloneIds(array $participants): array
    {
        $ids = [];
        foreach ($participants as $participant) {
            if (! self::looksLikeGroup($participant)) {
                $ids[] = (int) ($participant['user_id'] ?? $participant['userId'] ?? 0);
            }
        }

        return array_values(array_filter($ids, fn (int $id) => $id > 0));
    }

    public static function hasGroup(array $participants): bool
    {
        foreach ($participants as $participant) {
            if (self::looksLikeGroup($participant)) {
                return true;
            }
        }

        return false;
    }

    /** Convert a stored-format list to the bill snapshot format. */
    public static function toBillFormat(array $participants): array
    {
        return array_map(fn (array $p) => self::convertEntry($p, 'userId'), $participants);
    }

    /** Convert a bill snapshot list to the stored format. */
    public static function fromBillFormat(array $participants): array
    {
        return array_map(fn (array $p) => self::convertEntry($p, 'user_id'), $participants);
    }

    /**
     * Percent of a standalone person participant. A group member has
     * no own percent (the group settles as one), so this is null for
     * them — callers syncing the legacy partner percent rely on that.
     */
    public static function percentFor(array $participants, ?int $userId, string $key = 'user_id'): int|float|null
    {
        if ($userId === null) {
            return null;
        }

        foreach ($participants as $participant) {
            if (! self::looksLikeGroup($participant)
                && (int) ($participant[$key] ?? $participant['user_id'] ?? $participant['userId'] ?? 0) === $userId) {
                return $participant['percent'];
            }
        }

        return null;
    }

    /** Whether the user is a standalone person participant. */
    public static function contains(array $participants, ?int $userId, string $key = 'user_id'): bool
    {
        return self::percentFor($participants, $userId, $key) !== null;
    }

    /**
     * Append a standalone person participant with the given percent,
     * scaling the existing participants proportionally so the list
     * still sums to 100. A member already taking part (standalone or
     * in a group) is left untouched.
     */
    public static function appendWithPercent(array $participants, int $userId, int|float $percent, string $key = 'user_id'): array
    {
        if (self::containsMember($participants, $userId)) {
            return $participants;
        }

        $percent = self::percent(max(0.0, min(100.0, (float) $percent)));
        $scaled = self::renormalize($participants, 100 - (float) $percent, $key);
        $scaled[] = [$key => $userId, 'percent' => $percent];

        return $scaled;
    }

    /**
     * Set one standalone participant's percent and scale the others
     * (groups included, as one entry each) proportionally to the
     * remainder, keeping the sum at exactly 100.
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
            fn (array $p) => self::participantId($p) !== 'u'.$userId,
        ));
        $scaledOthers = self::renormalize($others, 100 - (float) $percent, $key);
        $scaledById = [];
        foreach ($scaledOthers as $other) {
            $scaledById[self::participantId($other)] = $other['percent'];
        }

        return array_map(function (array $p) use ($userId, $percent, $scaledById) {
            $p['percent'] = self::participantId($p) === 'u'.$userId
                ? $percent
                : $scaledById[self::participantId($p)];

            return $p;
        }, $participants);
    }

    /**
     * Scale percents proportionally to the target sum (equal split when
     * every percent is zero), fixing rounding on the largest entry so
     * the result sums to the target exactly. Entry shapes (person /
     * group) are preserved.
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
            $entry = self::convertEntry($participant, $key);
            $entry['percent'] = self::percent($share * $targetSum);
            $result[] = $entry;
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
     * Drop a member from the list without rescaling: a standalone
     * person entry goes away, a group loses the member — converting
     * to a person participant when one member is left, and going away
     * when none is. Percents are untouched, so the caller decides how
     * to renormalize.
     */
    public static function withoutMember(array $participants, int $userId, string $key = 'user_id'): array
    {
        $result = [];
        foreach ($participants as $participant) {
            if (! self::looksLikeGroup($participant)) {
                if ((int) ($participant['user_id'] ?? $participant['userId'] ?? 0) !== $userId) {
                    $result[] = self::convertEntry($participant, $key);
                }
                continue;
            }
            $memberIds = array_values(array_filter(
                self::memberIdsOf($participant),
                fn (int $id) => $id !== $userId,
            ));
            if (count($memberIds) >= 2) {
                $result[] = self::groupEntry(
                    ['id' => (string) $participant['id'], 'name' => (string) $participant['name'], 'member_ids' => $memberIds],
                    $participant['percent'],
                    $key,
                );
            } elseif (count($memberIds) === 1) {
                $result[] = [$key => $memberIds[0], 'percent' => $participant['percent']];
            }
        }

        return $result;
    }

    /**
     * When a partial member becomes the utility-split partner and a
     * participant list is stored without them as a standalone person,
     * add them with the household partner percent and scale the rest.
     * A partial member found inside a group is taken out of it first
     * (the group converts/shrinks as on member removal). Without a
     * stored list the derived default already covers them.
     */
    public static function ensurePartialParticipant(Household $household, User $partial): void
    {
        $settings = UtilitiesSettings::resolve($household->utilities_settings);
        $stored = self::normalizeStored($settings['split_participants'] ?? null);
        if ($stored === [] || self::contains($stored, (int) $partial->id)) {
            return;
        }

        $base = self::containsMember($stored, (int) $partial->id)
            ? self::withoutMember($stored, (int) $partial->id)
            : $stored;
        $settings['split_participants'] = self::appendWithPercent(
            $base,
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
        if ($stored === [] || ! self::containsMember($stored, $userId)) {
            return;
        }

        $remaining = self::withoutMember($stored, $userId);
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

    private static function looksLikeGroup(array $entry): bool
    {
        return array_key_exists('member_user_ids', $entry)
            || array_key_exists('memberUserIds', $entry)
            || (array_key_exists('id', $entry) && array_key_exists('name', $entry));
    }

    /**
     * Parse a group entry's identity fields, or null when invalid:
     * stable non-empty id (never colliding with the 'u<id>' person
     * ids or the pseudo participants), 1–60 character name, at least
     * two distinct member ids.
     *
     * @return ?array{id: string, name: string, member_ids: array<int, int>}
     */
    private static function parseGroup(mixed $entry): ?array
    {
        if (! is_array($entry)) {
            return null;
        }
        $id = $entry['id'] ?? null;
        $name = $entry['name'] ?? null;
        $memberIds = $entry['member_user_ids'] ?? $entry['memberUserIds'] ?? null;
        if (! is_string($id) || trim($id) === '' || mb_strlen($id) > 64
            || preg_match('/^u\d+$/', $id) === 1
            || in_array($id, ['household', 'partner'], true)) {
            return null;
        }
        if (! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 60) {
            return null;
        }
        if (! is_array($memberIds) || count($memberIds) < 2) {
            return null;
        }
        $ids = [];
        foreach ($memberIds as $memberId) {
            if (! is_numeric($memberId) || (int) $memberId <= 0 || in_array((int) $memberId, $ids, true)) {
                return null;
            }
            $ids[] = (int) $memberId;
        }

        return ['id' => $id, 'name' => trim($name), 'member_ids' => $ids];
    }

    /** Hungarian message for the first invalid group field found. */
    private static function groupError(array $entry): string
    {
        $name = $entry['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 60) {
            return 'A csoport nevének 1–60 karakter hosszúnak kell lennie.';
        }
        $memberIds = $entry['member_user_ids'] ?? $entry['memberUserIds'] ?? null;
        if (! is_array($memberIds) || count($memberIds) < 2) {
            return 'Egy csoportban legalább két tagnak kell lennie.';
        }

        return 'A csoport adatai érvénytelenek.';
    }

    /**
     * @param  array{id: string, name: string, member_ids: array<int, int>}  $group
     * @return array<string, mixed>
     */
    private static function groupEntry(array $group, int|float $percent, string $key): array
    {
        return [
            'id' => $group['id'],
            'name' => $group['name'],
            $key === 'userId' ? 'memberUserIds' : 'member_user_ids' => $group['member_ids'],
            'percent' => $percent,
        ];
    }

    /** Rebuild an entry in the requested key format, percent kept. */
    private static function convertEntry(array $entry, string $key): array
    {
        if (self::looksLikeGroup($entry)) {
            return self::groupEntry(
                [
                    'id' => (string) ($entry['id'] ?? ''),
                    'name' => (string) ($entry['name'] ?? ''),
                    'member_ids' => self::memberIdsOf($entry),
                ],
                $entry['percent'] ?? 0,
                $key,
            );
        }

        return [
            $key => (int) ($entry['user_id'] ?? $entry['userId'] ?? 0),
            'percent' => $entry['percent'] ?? 0,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function normalizeList(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            return [];
        }

        $list = [];
        $seenMembers = [];
        $seenParticipantIds = [];
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                return [];
            }
            $percent = $entry['percent'] ?? null;
            if (! is_numeric($percent) || (float) $percent < 0 || (float) $percent > 100) {
                return [];
            }
            if (self::looksLikeGroup($entry)) {
                $group = self::parseGroup($entry);
                if ($group === null || isset($seenParticipantIds[$group['id']])) {
                    return [];
                }
                foreach ($group['member_ids'] as $memberId) {
                    if (isset($seenMembers[$memberId])) {
                        return [];
                    }
                    $seenMembers[$memberId] = true;
                }
                $seenParticipantIds[$group['id']] = true;
                $list[] = self::groupEntry($group, self::percent((float) $percent), $key);

                continue;
            }
            $userId = $entry['user_id'] ?? $entry['userId'] ?? null;
            if (! is_numeric($userId) || (int) $userId <= 0 || isset($seenMembers[(int) $userId])) {
                return [];
            }
            $seenMembers[(int) $userId] = true;
            $list[] = [$key => (int) $userId, 'percent' => self::percent((float) $percent)];
        }

        return $list;
    }

    private static function sumsTo100(array $list): bool
    {
        return round(array_sum(array_map(fn (array $p) => (float) $p['percent'], $list)), 2) === 100.0;
    }
}
