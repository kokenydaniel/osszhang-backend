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
 */
class UtilityBalanceService
{
    /** Pseudo participant for the household side when it has no person. */
    private const HOUSEHOLD_KEY = 'household';

    /** Pseudo participant for the partner side when no partner is set. */
    private const PARTNER_KEY = 'partner';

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
     *     participants: array<int, array{user_id: ?int, name: string, share_total: float, paid_total: float, balance: float}>,
     *     transfers: array<int, array{from_user_id: ?int, from_name: string, to_user_id: ?int, to_name: string, amount: float}>,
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
        $householdSideParticipants = array_values(array_filter(
            $defaultParticipants,
            fn (array $p) => (int) $p['user_id'] !== $partnerId
                && ($roles[(int) $p['user_id']] ?? null) !== 'partial',
        ));
        $participantIds = array_map(
            fn (array $p) => (int) $p['user_id'],
            $defaultParticipants,
        );
        $firstHouseholdSideId = $householdSideParticipants !== []
            ? (int) $householdSideParticipants[0]['user_id']
            : null;

        // Participant entries keyed by user key / pseudo key, in
        // first-seen order with the default participants first.
        $entries = [];
        $ensureEntry = function (string $key) use (&$entries, $names): void {
            if (! isset($entries[$key])) {
                $entries[$key] = [
                    'user_id' => self::keyUserId($key),
                    'name' => self::keyName($key, $names),
                    'share_total' => 0.0,
                    'paid_total' => 0.0,
                ];
            }
        };
        foreach ($defaultParticipants as $participant) {
            $ensureEntry(self::userKey((int) $participant['user_id']));
        }

        $breakdown = [];
        $unpaidBills = [];
        $partnerOwes = 0.0;
        $householdOwes = 0.0;
        $householdPaidTotal = 0.0;
        $partnerPaidTotal = 0.0;

        foreach ($bills as $bill) {
            if (self::isLegacySettlementBill($bill, $household, $crypto)) {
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

            $payerKey = match (true) {
                $paidByUserId !== null => self::userKey($paidByUserId),
                $paidBy === UtilitySplit::PAID_BY_PARTNER => $partnerKey,
                $paidBy === UtilitySplit::PAID_BY_HOUSEHOLD => $firstHouseholdSideId !== null
                    ? self::userKey($firstHouseholdSideId)
                    : self::HOUSEHOLD_KEY,
                default => null,
            };

            // Who the payment is credited to in the balances. The
            // configured participant list is the single source: a
            // payer in it (or the partner / a partial participant) is
            // credited personally; a full member outside the list is
            // credited over the household-side participants, exactly
            // like a legacy household-side payment.
            $credits = [];
            if ($payerKey !== null) {
                $payerTakesPart = $paidByUserId !== null && (
                    in_array($paidByUserId, $participantIds, true)
                    || $paidByUserId === $partnerId
                    || ($roles[$paidByUserId] ?? null) === 'partial'
                );
                if ($paidByUserId !== null && $payerTakesPart) {
                    $credits = [['key' => $payerKey, 'amount' => $total]];
                } elseif ($paidByUserId === null && $paidBy === UtilitySplit::PAID_BY_PARTNER) {
                    $credits = [['key' => $partnerKey, 'amount' => $total]];
                } elseif ($householdSideParticipants !== []) {
                    $credits = array_map(
                        fn (array $bearer) => [
                            'key' => $bearer['key'],
                            'amount' => $bearer['amount'],
                        ],
                        $this->householdSideBearers($total, 100.0, $householdSideParticipants),
                    );
                } else {
                    $credits = [['key' => $payerKey, 'amount' => $total]];
                }
            }
            $payerIsPartner = $paidByUserId !== null
                ? $paidByUserId === $partnerId
                : $paidBy === UtilitySplit::PAID_BY_PARTNER;

            $bearers = $this->bearers(
                $s,
                $total,
                $splitRule,
                $partnerKey,
                $householdSideParticipants,
                $participantIds,
                $partnerId,
                $roles,
            );

            $item = [
                'bill_id' => (int) $bill->id,
                'name' => (string) ($s['type'] ?? ''),
                'total' => round($total, 2),
                'due_date' => $bill->due_date !== null ? (string) $bill->due_date : null,
                'paid_by_user_id' => $payerKey !== null ? self::keyUserId($payerKey) : null,
                'paid_by_name' => $payerKey !== null ? self::keyName($payerKey, $names) : null,
                'credited_to_user_ids' => array_values(array_filter(array_map(
                    fn (array $credit) => self::keyUserId($credit['key']),
                    $credits,
                ), fn (?int $id) => $id !== null)),
                'split_rule' => $splitRule,
                'shares' => array_map(fn (array $bearer) => [
                    'user_id' => self::keyUserId($bearer['key']),
                    'name' => self::keyName($bearer['key'], $names),
                    'percent' => $bearer['percent'],
                    'amount' => $bearer['amount'],
                ], $bearers),
            ];

            if ($payerKey === null) {
                $unpaidBills[] = $item;
                continue;
            }

            foreach ($credits as $credit) {
                $ensureEntry($credit['key']);
                $entries[$credit['key']]['paid_total'] += $credit['amount'];
            }
            if ($payerIsPartner) {
                $partnerPaidTotal += $total;
            } else {
                $householdPaidTotal += $total;
            }

            foreach ($bearers as $bearer) {
                $ensureEntry($bearer['key']);
                $entries[$bearer['key']]['share_total'] += $bearer['amount'];

                // Legacy gross figures: what the partner owes the rest
                // and what the rest owes the partner, before netting.
                if ($bearer['key'] === $partnerKey && ! $payerIsPartner) {
                    $partnerOwes += $bearer['amount'];
                }
                if ($bearer['key'] !== $partnerKey && $payerIsPartner) {
                    $householdOwes += $bearer['amount'];
                }
            }

            $breakdown[] = $item;
        }

        $participants = [];
        foreach ($entries as $entry) {
            $participants[] = [
                'user_id' => $entry['user_id'],
                'name' => $entry['name'],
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
     * Who bears a bill's cost: [{key, percent, amount}] with amounts
     * summing exactly to the total (rounding remainder on the largest
     * share).
     */
    private function bearers(
        array $s,
        float $total,
        string $splitRule,
        string $partnerKey,
        array $householdSideParticipants,
        array $participantIds = [],
        ?int $partnerId = null,
        array $roles = [],
    ): array {
        $privateOwnerUserId = isset($s['privateOwnerUserId']) ? (int) $s['privateOwnerUserId'] : null;
        if ($privateOwnerUserId !== null && $privateOwnerUserId > 0) {
            $ownerTakesPart = in_array($privateOwnerUserId, $participantIds, true)
                || $privateOwnerUserId === $partnerId
                || ($roles[$privateOwnerUserId] ?? null) === 'partial';
            if ($ownerTakesPart) {
                return [[
                    'key' => self::userKey($privateOwnerUserId),
                    'percent' => 100,
                    'amount' => round($total, 2),
                ]];
            }
            // A private owner who is a full member outside the
            // participant list: the household-side participants bear
            // it, so the owner shown and the settlement participants
            // always agree (mirrors the frontend).
            if ($householdSideParticipants !== []) {
                return $this->householdSideBearers($total, 100.0, $householdSideParticipants);
            }

            return [[
                'key' => self::userKey($privateOwnerUserId),
                'percent' => 100,
                'amount' => round($total, 2),
            ]];
        }

        if ($splitRule === UtilitySplit::RULE_PARTNER_PRIVATE) {
            return [[
                'key' => $partnerKey,
                'percent' => 100,
                'amount' => round($total, 2),
            ]];
        }

        if ($splitRule === UtilitySplit::RULE_HOUSEHOLD_PRIVATE) {
            return $this->householdSideBearers($total, 100.0, $householdSideParticipants);
        }

        $splitParticipants = UtilitySplitParticipants::normalizeBill($s['splitParticipants'] ?? null);
        if ($splitParticipants !== null) {
            $bearers = array_map(fn (array $p) => [
                'key' => self::userKey((int) $p['userId']),
                'percent' => $p['percent'],
                'amount' => round($total * (float) $p['percent'] / 100, 2),
            ], $splitParticipants);

            return self::fixRounding($bearers, $total);
        }

        // Legacy shared bill: partner share by the bill's ratio
        // snapshot, remainder shared by the household-side participants
        // in proportion to their percents (or the pseudo household).
        $partnerSharePercent = $s['partnerSharePercent'] ?? null;
        $partnerAmount = UtilitySplit::partnerShare($total, $partnerSharePercent);
        $remainder = round($total - $partnerAmount, 2);
        $partnerPercent = UtilitySplit::normalizePartnerSharePercent($partnerSharePercent);

        return [
            ...$this->householdSideBearers(
                $remainder,
                100 - (float) $partnerPercent,
                $householdSideParticipants,
            ),
            [
                'key' => $partnerKey,
                'percent' => $partnerPercent,
                'amount' => $partnerAmount,
            ],
        ];
    }

    /**
     * Split an amount among the household-side participants in
     * proportion to their default percents (equal when those are all
     * zero), or to the pseudo household participant when there is no
     * household-side person.
     */
    private function householdSideBearers(float $amount, float $percentTotal, array $householdSideParticipants): array
    {
        if ($householdSideParticipants === []) {
            return [[
                'key' => self::HOUSEHOLD_KEY,
                'percent' => UtilitySplitParticipants::percent($percentTotal),
                'amount' => round($amount, 2),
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
                'key' => self::userKey((int) $participant['user_id']),
                'percent' => UtilitySplitParticipants::percent($percentTotal * $fraction),
                'amount' => round($amount * $fraction, 2),
            ];
        }

        return self::fixRounding($bearers, $amount);
    }

    /** Adjust the largest share so amounts sum exactly to the total. */
    private static function fixRounding(array $bearers, float $total): array
    {
        if ($bearers === []) {
            return $bearers;
        }

        $diff = round($total - array_sum(array_column($bearers, 'amount')), 2);
        if ($diff != 0.0) {
            $largest = 0;
            foreach ($bearers as $index => $bearer) {
                if ($bearer['amount'] > $bearers[$largest]['amount']) {
                    $largest = $index;
                }
            }
            $bearers[$largest]['amount'] = round($bearers[$largest]['amount'] + $diff, 2);
        }

        return $bearers;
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
                    'from_user_id' => $debtors[$d]['participant']['user_id'],
                    'from_name' => $debtors[$d]['participant']['name'],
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
        return str_starts_with($key, 'u') ? (int) substr($key, 1) : null;
    }

    private static function keyName(string $key, array $names): string
    {
        return match ($key) {
            self::HOUSEHOLD_KEY => 'Háztartás',
            self::PARTNER_KEY => 'Partner',
            default => $names[self::keyUserId($key)] ?? 'Ismeretlen tag',
        };
    }

    private static function displayName(User $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return $name !== '' ? $name : (string) $user->username;
    }
}
