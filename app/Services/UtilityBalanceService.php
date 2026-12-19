<?php

namespace App\Services;

use App\Models\Household;
use App\Models\User;
use App\Models\Utility;
use App\Support\UtilitySplit;
use App\Support\UtilitySplitParticipants;
use Illuminate\Support\Collection;

/**
 * Utility-split balances.
 *
 * multiLedger() is the general computation: every bill's cost is borne
 * by its participant snapshot (or, for legacy bills, by the partner at
 * the bill's partnerSharePercent and the household-side participants
 * sharing the remainder), and whoever paid is credited the total.
 * Balances net paid against borne shares; transfers settle them with
 * the fewest payments. The legacy two-side totals are derived from the
 * same ledger, so old data produces exactly the old numbers.
 *
 * The configured default participant list is the single source of who
 * takes part (mirrors the frontend): a full member outside the list
 * who paid a bill is credited to the household-side participants, so
 * paying never silently adds a settlement participant who is not in
 * Settings. The breakdown still names the actual payer. Only an
 * explicit per-bill snapshot or private owner can bring another
 * person into the balances.
 *
 * A participant may be a group of members settling as one entry: a
 * payer who belongs to a group is credited to the group, a private
 * cost owned by a group member is borne by the group, and transfers
 * name the group (user ids null). Participant ids are 'u<userId>'
 * for a person and the stable group id for a group. A bill snapshot
 * naming a group member separately (recorded before the group
 * existed, or a private cost snapshotted as that person) is
 * canonicalized onto the group, so a group member never appears as
 * an extra participant row; only a snapshot participant with no
 * configured counterpart stays separate, as configured then.
 *
 * Shares are allocated in cents by largest remainder (floor each
 * exact share, hand the remaining cents to the largest fractional
 * remainders, ties in participant order), so the shares of a bill
 * always sum exactly to its total and an exact half of an odd total
 * stays an exact half instead of rounding up per bill. Balances
 * therefore sum to zero and the transfers match them exactly.
 */
class UtilityBalanceService
{
    /** Pseudo participant for the household side when it has no person. */
    private const HOUSEHOLD_KEY = 'household';

    /** Pseudo participant for the partner side when no partner is set. */
    private const PARTNER_KEY = 'partner';

    public static function isInternetBill(Utility $utility, ?Household $household = null, ?EncryptedRecordService $crypto = null): bool
    {
        $type = $utility->type;
        if ($household && $crypto) {
            $type = (string) ($crypto->utilityResolved($utility, $household)['type'] ?? $type);
        }

        return preg_match('/internet|wi-?fi|szélessáv|szelessav/iu', $type) === 1;
    }

    public static function isLegacySettlementBill(Utility $utility, ?Household $household = null, ?EncryptedRecordService $crypto = null): bool
    {
        $type = $utility->type;
        if ($household && $crypto) {
            $type = (string) ($crypto->utilityResolved($utility, $household)['type'] ?? $type);
        }

        return stripos($type, 'kiegyenlít') !== false;
    }

    /**
     * Participant balances, settling transfers and per-bill breakdown.
     * Only bills with a recorded payer count; the rest are listed under
     * unpaid_bills with their would-be shares.
     *
     * @return array{
     *     participants: array<int, array{participant_id: string, user_id: ?int, name: string, is_group: bool, member_user_ids: array<int, int>, share_total: float, paid_total: float, balance: float}>,
     *     transfers: array<int, array{from_participant_id: string, from_user_id: ?int, from_name: string, to_participant_id: string, to_user_id: ?int, to_name: string, amount: float}>,
     *     breakdown: array<int, array<string, mixed>>,
     *     unpaid_bills: array<int, array<string, mixed>>,
     *     partner_owes: float, household_owes: float,
     *     household_paid_total: float, partner_paid_total: float,
     * }
     */
    public function multiLedger(Collection $bills, Household $household, EncryptedRecordService $crypto): array
    {
        $members = User::query()
            ->where('household_id', $household->id)
            ->get();
        $names = $members
            ->mapWithKeys(fn (User $u) => [(int) $u->id => self::displayName($u)])
            ->all();
        $roles = $members
            ->mapWithKeys(fn (User $u) => [(int) $u->id => (string) $u->role])
            ->all();

        $partnerId = $household->utility_split_partner_id !== null
            ? (int) $household->utility_split_partner_id
            : null;
        $partnerKey = $partnerId !== null ? self::userKey($partnerId) : self::PARTNER_KEY;

        $defaultParticipants = $household->utilitySplitParticipants();
        // The partner side as a participant: the partner personally,
        // or their group when the partner belongs to a configured
        // group — a group member never gets a separate row.
        $partnerEntry = UtilitySplitParticipants::entryForMember($defaultParticipants, $partnerId);
        $partnerBearer = $partnerEntry !== null
            && UtilitySplitParticipants::isGroup($partnerEntry)
            ? [
                'key' => UtilitySplitParticipants::participantId($partnerEntry),
                'meta' => self::entryMeta($partnerEntry, $names),
            ]
            : ['key' => $partnerKey, 'meta' => self::keyMeta($partnerKey, $names)];
        // Household side: default participants that neither contain
        // the partner nor are a partial person. A group on the
        // household side counts as one participant.
        $householdSideParticipants = array_values(array_filter(
            $defaultParticipants,
            function (array $p) use ($partnerId, $roles) {
                if (UtilitySplitParticipants::isGroup($p)) {
                    return $partnerId === null
                        || ! in_array($partnerId, UtilitySplitParticipants::memberIdsOf($p), true);
                }
                $userId = (int) $p['user_id'];

                return $userId !== $partnerId && ($roles[$userId] ?? null) !== 'partial';
            },
        ));
        $firstHouseholdSide = $householdSideParticipants[0] ?? null;

        // Participant entries keyed by participant id / pseudo key, in
        // first-seen order with the default participants first.
        $entries = [];
        $ensureEntry = function (string $key, ?array $meta = null) use (&$entries, $names): void {
            if (! isset($entries[$key])) {
                $entries[$key] = [
                    ...($meta ?? self::keyMeta($key, $names)),
                    'share_total' => 0.0,
                    'paid_total' => 0.0,
                ];
            }
        };
        foreach ($defaultParticipants as $participant) {
            $ensureEntry(
                UtilitySplitParticipants::participantId($participant),
                self::entryMeta($participant, $names),
            );
        }

        $breakdown = [];
        $unpaidBills = [];
        $partnerOwes = 0.0;
        $householdOwes = 0.0;
        $householdPaidTotal = 0.0;
        $partnerPaidTotal = 0.0;

        foreach ($bills as $bill) {
            if (self::isLegacySettlementBill($bill, $household, $crypto) || self::isInternetBill($bill, $household, $crypto)) {
                continue;
            }

            $s = $crypto->utilityResolved($bill, $household);
            $total = (float) ($s['total'] ?? 0);
            $paidBy = UtilitySplit::normalizePaidBy(
                isset($s['paid_by']) ? (string) $s['paid_by'] : null,
            );
            $splitRule = UtilitySplit::normalizeSplitRule(
                isset($s['split_rule']) ? (string) $s['split_rule'] : null,
            );
            $paidByUserId = isset($s['paidByUserId']) ? (int) $s['paidByUserId'] : null;
            if ($paidByUserId !== null && $paidByUserId <= 0) {
                $paidByUserId = null;
            }

            $hasPayer = $paidByUserId !== null
                || $paidBy === UtilitySplit::PAID_BY_PARTNER
                || $paidBy === UtilitySplit::PAID_BY_HOUSEHOLD;
            // The actual payer shown in the breakdown: the person when
            // recorded, otherwise the side's representative (the
            // partner, or the first household-side participant — a
            // group name when that participant is a group).
            $payerDisplay = match (true) {
                $paidByUserId !== null => [
                    'user_id' => $paidByUserId,
                    'name' => $names[$paidByUserId] ?? 'Ismeretlen tag',
                ],
                $paidBy === UtilitySplit::PAID_BY_PARTNER => [
                    'user_id' => $partnerId,
                    'name' => self::keyName($partnerKey, $names),
                ],
                $paidBy === UtilitySplit::PAID_BY_HOUSEHOLD && $firstHouseholdSide !== null => [
                    'user_id' => UtilitySplitParticipants::isGroup($firstHouseholdSide)
                        ? null
                        : (int) $firstHouseholdSide['user_id'],
                    'name' => self::entryMeta($firstHouseholdSide, $names)['name'],
                ],
                $paidBy === UtilitySplit::PAID_BY_HOUSEHOLD => [
                    'user_id' => null,
                    'name' => self::keyName(self::HOUSEHOLD_KEY, $names),
                ],
                default => ['user_id' => null, 'name' => null],
            };

            // Who the payment is credited to in the balances. The
            // configured participant list is the single source: a
            // payer taking part in it is credited to their participant
            // (their group when they are a group member), the partner /
            // a partial participant personally; a full member outside
            // the list is credited over the household-side
            // participants, exactly like a legacy household-side
            // payment.
            $credits = [];
            if ($hasPayer) {
                $payerEntry = UtilitySplitParticipants::entryForMember(
                    $defaultParticipants,
                    $paidByUserId,
                );
                if ($payerEntry !== null) {
                    $credits = [[
                        'key' => UtilitySplitParticipants::participantId($payerEntry),
                        'meta' => self::entryMeta($payerEntry, $names),
                        'amount' => $total,
                    ]];
                } elseif ($paidByUserId !== null
                    && ($paidByUserId === $partnerId || ($roles[$paidByUserId] ?? null) === 'partial')) {
                    $key = self::userKey($paidByUserId);
                    $credits = [['key' => $key, 'meta' => self::keyMeta($key, $names), 'amount' => $total]];
                } elseif ($paidByUserId === null && $paidBy === UtilitySplit::PAID_BY_PARTNER) {
                    $credits = [[
                        'key' => $partnerBearer['key'],
                        'meta' => $partnerBearer['meta'],
                        'amount' => $total,
                    ]];
                } elseif ($householdSideParticipants !== []) {
                    $credits = array_map(
                        fn (array $bearer) => [
                            'key' => $bearer['key'],
                            'meta' => $bearer['meta'],
                            'amount' => $bearer['amount'],
                        ],
                        $this->householdSideBearers($total, 100.0, $householdSideParticipants, $names),
                    );
                } else {
                    $key = $paidByUserId !== null ? self::userKey($paidByUserId) : self::HOUSEHOLD_KEY;
                    $credits = [['key' => $key, 'meta' => self::keyMeta($key, $names), 'amount' => $total]];
                }
            }
            // The partner side paid when the payment was credited to
            // the partner participant (the partner personally, or
            // their group).
            $payerIsPartner = $hasPayer && in_array(
                $partnerBearer['key'],
                array_column($credits, 'key'),
                true,
            );

            $bearers = $this->bearers(
                $s,
                $total,
                $splitRule,
                $partnerBearer,
                $householdSideParticipants,
                $defaultParticipants,
                $partnerId,
                $roles,
                $names,
            );

            $item = [
                'bill_id' => (int) $bill->id,
                'name' => (string) ($s['type'] ?? ''),
                'total' => round($total, 2),
                'due_date' => $bill->due_date !== null ? (string) $bill->due_date : null,
                'paid_by_user_id' => $payerDisplay['user_id'],
                'paid_by_name' => $payerDisplay['name'],
                'credited_to_user_ids' => array_values(array_filter(array_map(
                    fn (array $credit) => self::keyUserId($credit['key']),
                    $credits,
                ), fn (?int $id) => $id !== null)),
                'credited_to_participant_ids' => array_map(
                    fn (array $credit) => $credit['key'],
                    $credits,
                ),
                'split_rule' => $splitRule,
                'shares' => array_map(fn (array $bearer) => [
                    'participant_id' => $bearer['key'],
                    'user_id' => $bearer['meta']['user_id'],
                    'name' => $bearer['meta']['name'],
                    'is_group' => $bearer['meta']['is_group'],
                    'member_user_ids' => $bearer['meta']['member_user_ids'],
                    'percent' => $bearer['percent'],
                    'amount' => $bearer['amount'],
                ], $bearers),
            ];

            if (! $hasPayer) {
                $unpaidBills[] = $item;
                continue;
            }

            foreach ($credits as $credit) {
                $ensureEntry($credit['key'], $credit['meta']);
                $entries[$credit['key']]['paid_total'] += $credit['amount'];
            }
            if ($payerIsPartner) {
                $partnerPaidTotal += $total;
            } else {
                $householdPaidTotal += $total;
            }

            foreach ($bearers as $bearer) {
                $ensureEntry($bearer['key'], $bearer['meta']);
                $entries[$bearer['key']]['share_total'] += $bearer['amount'];

                // Legacy gross figures: what the partner owes the rest
                // and what the rest owes the partner, before netting.
                if ($bearer['key'] === $partnerBearer['key'] && ! $payerIsPartner) {
                    $partnerOwes += $bearer['amount'];
                }
                if ($bearer['key'] !== $partnerBearer['key'] && $payerIsPartner) {
                    $householdOwes += $bearer['amount'];
                }
            }

            $breakdown[] = $item;
        }

        $participants = [];
        foreach ($entries as $entry) {
            $participants[] = [
                'participant_id' => $entry['participant_id'],
                'user_id' => $entry['user_id'],
                'name' => $entry['name'],
                'is_group' => $entry['is_group'],
                'member_user_ids' => $entry['member_user_ids'],
                'share_total' => round($entry['share_total'], 2),
                'paid_total' => round($entry['paid_total'], 2),
                'balance' => round($entry['paid_total'] - $entry['share_total'], 2),
            ];
        }

        return [
            'participants' => $participants,
            'transfers' => self::transfers($participants),
            'breakdown' => $breakdown,
            'unpaid_bills' => $unpaidBills,
            'partner_owes' => round($partnerOwes, 2),
            'household_owes' => round($householdOwes, 2),
            'household_paid_total' => round($householdPaidTotal, 2),
            'partner_paid_total' => round($partnerPaidTotal, 2),
        ];
    }

    /**
     * Who bears a bill's cost: [{key, meta, percent, amount}] with
     * amounts summing exactly to the total (largest-remainder
     * allocation in cents). A group bears as one entry, and a group
     * member named separately in a snapshot bears through the group.
     *
     * @param  array{key: string, meta: array<string, mixed>}  $partnerBearer
     */
    private function bearers(
        array $s,
        float $total,
        string $splitRule,
        array $partnerBearer,
        array $householdSideParticipants,
        array $defaultParticipants = [],
        ?int $partnerId = null,
        array $roles = [],
        array $names = [],
    ): array {
        // Private cost borne by a group snapshot: the group bears
        // all, canonicalized onto the configured group when the
        // snapshot group overlaps it.
        $privateGroup = UtilitySplitParticipants::canonicalizePrivateOwnerParticipant(
            UtilitySplitParticipants::normalizePrivateOwnerParticipant(
                $s['privateOwnerParticipant'] ?? null,
            ),
            $defaultParticipants,
        );
        if ($privateGroup !== null) {
            $entry = [...$privateGroup, 'percent' => 100];

            return [[
                'key' => $privateGroup['id'],
                'meta' => self::entryMeta($entry, $names),
                'percent' => 100,
                'amount' => round($total, 2),
            ]];
        }

        $privateOwnerUserId = isset($s['privateOwnerUserId']) ? (int) $s['privateOwnerUserId'] : null;
        if ($privateOwnerUserId !== null && $privateOwnerUserId > 0) {
            $ownerEntry = UtilitySplitParticipants::entryForMember(
                $defaultParticipants,
                $privateOwnerUserId,
            );
            if ($ownerEntry !== null) {
                // Standalone owner bears personally; a group member's
                // private cost is borne by their group as one.
                return [[
                    'key' => UtilitySplitParticipants::participantId($ownerEntry),
                    'meta' => self::entryMeta($ownerEntry, $names),
                    'percent' => 100,
                    'amount' => round($total, 2),
                ]];
            }
            if ($privateOwnerUserId === $partnerId
                || ($roles[$privateOwnerUserId] ?? null) === 'partial') {
                $key = self::userKey($privateOwnerUserId);

                return [[
                    'key' => $key,
                    'meta' => self::keyMeta($key, $names),
                    'percent' => 100,
                    'amount' => round($total, 2),
                ]];
            }
            // A private owner who is a full member outside the
            // participant list: the household-side participants bear
            // it, so the owner shown and the settlement participants
            // always agree (mirrors the frontend).
            if ($householdSideParticipants !== []) {
                return $this->householdSideBearers($total, 100.0, $householdSideParticipants, $names);
            }
            $key = self::userKey($privateOwnerUserId);

            return [[
                'key' => $key,
                'meta' => self::keyMeta($key, $names),
                'percent' => 100,
                'amount' => round($total, 2),
            ]];
        }

        if ($splitRule === UtilitySplit::RULE_PARTNER_PRIVATE) {
            return [[
                'key' => $partnerBearer['key'],
                'meta' => $partnerBearer['meta'],
                'percent' => 100,
                'amount' => round($total, 2),
            ]];
        }

        if ($splitRule === UtilitySplit::RULE_HOUSEHOLD_PRIVATE) {
            return $this->householdSideBearers($total, 100.0, $householdSideParticipants, $names);
        }

        $splitParticipants = UtilitySplitParticipants::canonicalizeBillParticipants(
            UtilitySplitParticipants::normalizeBill($s['splitParticipants'] ?? null),
            $defaultParticipants,
        );
        if ($splitParticipants !== null) {
            $bearers = array_map(fn (array $p) => [
                'key' => UtilitySplitParticipants::participantId($p),
                'meta' => self::entryMeta($p, $names),
                'percent' => $p['percent'],
                'exact' => $total * (float) $p['percent'] / 100,
            ], $splitParticipants);

            return self::allocateAmounts($bearers, $total);
        }

        // Legacy shared bill: partner share by the bill's ratio
        // snapshot, remainder shared by the household-side participants
        // in proportion to their percents (a group as one), or the
        // pseudo household. With group participants but no partner
        // person there is no partner side to bear a share, so the
        // household-side participants bear the whole bill.
        if ($partnerId === null && UtilitySplitParticipants::hasGroup($defaultParticipants)) {
            return $this->householdSideBearers($total, 100.0, $householdSideParticipants, $names);
        }
        $partnerPercent = UtilitySplit::normalizePartnerSharePercent(
            $s['partnerSharePercent'] ?? null,
        );
        $householdPercent = 100 - (float) $partnerPercent;

        // One allocation over every bearer, so the partner share and
        // the household-side shares together sum exactly to the
        // total (an exact half of an odd total stays an exact half).
        return self::allocateAmounts([
            ...$this->householdSideExactBearers(
                $total * $householdPercent / 100,
                $householdPercent,
                $householdSideParticipants,
                $names,
            ),
            [
                'key' => $partnerBearer['key'],
                'meta' => $partnerBearer['meta'],
                'percent' => $partnerPercent,
                'exact' => $total * (float) $partnerPercent / 100,
            ],
        ], $total);
    }

    /**
     * Split an amount among the household-side participants in
     * proportion to their default percents (equal when those are all
     * zero; a group counts as one participant), or to the pseudo
     * household participant when there is no household-side entry.
     */
    private function householdSideBearers(float $amount, float $percentTotal, array $householdSideParticipants, array $names = []): array
    {
        return self::allocateAmounts(
            $this->householdSideExactBearers($amount, $percentTotal, $householdSideParticipants, $names),
            $amount,
        );
    }

    /**
     * Household-side bearers with their exact (unrounded) shares, for
     * allocateAmounts() to turn into cent amounts.
     */
    private function householdSideExactBearers(float $amount, float $percentTotal, array $householdSideParticipants, array $names = []): array
    {
        if ($householdSideParticipants === []) {
            return [[
                'key' => self::HOUSEHOLD_KEY,
                'meta' => self::keyMeta(self::HOUSEHOLD_KEY, $names),
                'percent' => UtilitySplitParticipants::percent($percentTotal),
                'exact' => $amount,
            ]];
        }

        $weights = array_map(fn (array $p) => (float) $p['percent'], $householdSideParticipants);
        $weightSum = array_sum($weights);
        if ($weightSum <= 0) {
            $weights = array_fill(0, count($weights), 1.0);
            $weightSum = (float) count($weights);
        }

        $bearers = [];
        foreach ($householdSideParticipants as $index => $participant) {
            $fraction = $weights[$index] / $weightSum;
            $bearers[] = [
                'key' => UtilitySplitParticipants::participantId($participant),
                'meta' => self::entryMeta($participant, $names),
                'percent' => UtilitySplitParticipants::percent($percentTotal * $fraction),
                'exact' => $amount * $fraction,
            ];
        }

        return $bearers;
    }

    /**
     * Largest-remainder allocation in cents: floor every exact share
     * to the cent, then hand the remaining cents one each to the
     * largest fractional remainders (ties in bearer order, so the
     * result is deterministic). Amounts sum exactly to the total;
     * no share is rounded up on its own, so exact halves of odd
     * totals stay exact halves and balances net to zero.
     */
    private static function allocateAmounts(array $bearers, float $total): array
    {
        if ($bearers === []) {
            return $bearers;
        }

        $sign = $total < 0 ? -1 : 1;
        $totalCents = (int) round(abs($total) * 100);

        $floors = [];
        $fractions = [];
        foreach ($bearers as $index => $bearer) {
            $exactCents = abs((float) $bearer['exact']) * 100;
            // Nudge float noise (667249.9999999 for an exact half)
            // back onto the cent it represents.
            $floors[$index] = (int) floor($exactCents + 1e-6);
            $fractions[$index] = $exactCents - $floors[$index];
        }

        $cents = $floors;
        $remainder = $totalCents - array_sum($floors);
        $order = array_keys($bearers);
        // Largest fractional remainder first; ties keep bearer order.
        usort($order, fn (int $a, int $b) => ($fractions[$b] <=> $fractions[$a]) ?: ($a <=> $b));
        $i = 0;
        while ($remainder > 0) {
            $cents[$order[$i % count($order)]]++;
            $remainder--;
            $i++;
        }
        // Exact shares summing above the total (percent rounding):
        // take cents back from the smallest fractional remainders.
        $i = 0;
        while ($remainder < 0) {
            $index = $order[count($order) - 1 - ($i % count($order))];
            if ($cents[$index] > 0) {
                $cents[$index]--;
                $remainder++;
            }
            $i++;
            if ($i > 10000) {
                break;
            }
        }

        foreach ($bearers as $index => $bearer) {
            unset($bearers[$index]['exact']);
            $bearers[$index]['amount'] = $sign * $cents[$index] / 100;
        }

        return array_values($bearers);
    }

    /**
     * Greedy minimal settling transfers: largest debtor pays largest
     * creditor first. Computed in cents so amounts are exact.
     */
    private static function transfers(array $participants): array
    {
        $debtors = [];
        $creditors = [];
        foreach ($participants as $participant) {
            $cents = (int) round($participant['balance'] * 100);
            if ($cents < 0) {
                $debtors[] = ['participant' => $participant, 'cents' => -$cents];
            } elseif ($cents > 0) {
                $creditors[] = ['participant' => $participant, 'cents' => $cents];
            }
        }
        usort($debtors, fn (array $a, array $b) => $b['cents'] <=> $a['cents']);
        usort($creditors, fn (array $a, array $b) => $b['cents'] <=> $a['cents']);

        $transfers = [];
        $d = 0;
        $c = 0;
        while ($d < count($debtors) && $c < count($creditors)) {
            $cents = min($debtors[$d]['cents'], $creditors[$c]['cents']);
            if ($cents > 0) {
                $transfers[] = [
                    'from_participant_id' => $debtors[$d]['participant']['participant_id'],
                    'from_user_id' => $debtors[$d]['participant']['user_id'],
                    'from_name' => $debtors[$d]['participant']['name'],
                    'to_participant_id' => $creditors[$c]['participant']['participant_id'],
                    'to_user_id' => $creditors[$c]['participant']['user_id'],
                    'to_name' => $creditors[$c]['participant']['name'],
                    'amount' => round($cents / 100, 2),
                ];
            }
            $debtors[$d]['cents'] -= $cents;
            $creditors[$c]['cents'] -= $cents;
            if ($debtors[$d]['cents'] === 0) {
                $d++;
            }
            if ($creditors[$c]['cents'] === 0) {
                $c++;
            }
        }

        return $transfers;
    }

    /**
     * Viewer-independent totals from the household side, for dashboard /
     * settlement summaries: partner_owes is what the partner owes the
     * household, household_owes the reverse, and net_amount is
     * partner_owes - household_owes (positive: partner owes household).
     *
     * @return array{partner_owes: float, household_owes: float, net_amount: float}
     */
    public function householdSideTotals(Collection $bills, Household $household, EncryptedRecordService $crypto): array
    {
        $ledger = $this->multiLedger($bills, $household, $crypto);

        return [
            'partner_owes' => $ledger['partner_owes'],
            'household_owes' => $ledger['household_owes'],
            'net_amount' => round($ledger['partner_owes'] - $ledger['household_owes'], 2),
        ];
    }

    public function compute(Collection $bills, User $viewer, bool $splitEnabled, Household $household, EncryptedRecordService $crypto): array
    {
        if (! $splitEnabled) {
            return [
                'partner_owes_us' => 0.0,
                'we_owe_partner' => 0.0,
                'we_paid_total' => 0.0,
                'partner_paid_total' => 0.0,
                'net_balance' => 0.0,
            ];
        }

        $ledger = $this->multiLedger($bills, $household, $crypto);

        $onHouseholdSide = $household->utility_split_partner_id === null
            || (int) $viewer->id !== (int) $household->utility_split_partner_id;

        if ($onHouseholdSide) {
            $partnerOwesUs = $ledger['partner_owes'];
            $weOwePartner = $ledger['household_owes'];
            $wePaidTotal = $ledger['household_paid_total'];
            $partnerPaidTotal = $ledger['partner_paid_total'];
        } else {
            $partnerOwesUs = $ledger['household_owes'];
            $weOwePartner = $ledger['partner_owes'];
            $wePaidTotal = $ledger['partner_paid_total'];
            $partnerPaidTotal = $ledger['household_paid_total'];
        }

        return [
            'partner_owes_us' => round($partnerOwesUs, 2),
            'we_owe_partner' => round($weOwePartner, 2),
            'we_paid_total' => round($wePaidTotal, 2),
            'partner_paid_total' => round($partnerPaidTotal, 2),
            'net_balance' => round($partnerOwesUs - $weOwePartner, 2),
        ];
    }

    private static function userKey(int $userId): string
    {
        return 'u'.$userId;
    }

    private static function keyUserId(string $key): ?int
    {
        // Only 'u<digits>' is a person; group ids never take that form.
        return preg_match('/^u(\d+)$/', $key, $m) === 1 ? (int) $m[1] : null;
    }

    private static function keyName(string $key, array $names): string
    {
        return match ($key) {
            self::HOUSEHOLD_KEY => 'Háztartás',
            self::PARTNER_KEY => 'Partner',
            default => $names[self::keyUserId($key)] ?? 'Ismeretlen tag',
        };
    }

    /**
     * Display metadata for a participant entry (person or group).
     *
     * @return array{participant_id: string, user_id: ?int, name: string, is_group: bool, member_user_ids: array<int, int>}
     */
    private static function entryMeta(array $entry, array $names): array
    {
        if (UtilitySplitParticipants::isGroup($entry)) {
            return [
                'participant_id' => (string) $entry['id'],
                'user_id' => null,
                'name' => (string) $entry['name'],
                'is_group' => true,
                'member_user_ids' => UtilitySplitParticipants::memberIdsOf($entry),
            ];
        }
        $userId = (int) ($entry['user_id'] ?? $entry['userId'] ?? 0);

        return [
            'participant_id' => self::userKey($userId),
            'user_id' => $userId,
            'name' => $names[$userId] ?? 'Ismeretlen tag',
            'is_group' => false,
            'member_user_ids' => [$userId],
        ];
    }

    /**
     * Display metadata for a bare participant/pseudo key.
     *
     * @return array{participant_id: string, user_id: ?int, name: string, is_group: bool, member_user_ids: array<int, int>}
     */
    private static function keyMeta(string $key, array $names): array
    {
        $userId = self::keyUserId($key);

        return [
            'participant_id' => $key,
            'user_id' => $userId,
            'name' => self::keyName($key, $names),
            'is_group' => false,
            'member_user_ids' => $userId !== null ? [$userId] : [],
        ];
    }

    private static function displayName(User $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return $name !== '' ? $name : (string) $user->username;
    }
}
