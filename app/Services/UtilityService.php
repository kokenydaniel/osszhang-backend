<?php

namespace App\Services;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilitySettlement;
use App\Support\AccessControl;
use App\Support\MonthDates;
use App\Support\HouseholdRole;
use App\Support\UtilitySplit;
use App\Support\UtilitySplitParticipants;
use Illuminate\Support\Facades\DB;

class UtilityService
{
    public function __construct(
        private readonly UtilityBalanceService $balance,
        private readonly TransactionSensitiveData $sensitive,
        private readonly HouseholdCipherService $cipher,
        private readonly UtilitySettlementService $settlements,
        private readonly EncryptedRecordService $crypto,
        private readonly WalletProvisioningService $wallets,
    ) {}

    public function formatSettlement(UtilitySettlement $s, Household $household, ?User $partner): array
    {
        $resolved = $this->crypto->settlementResolved($s, $household);
        $amount = (float) ($resolved['amount'] ?? 0);
        $direction = (string) ($resolved['direction'] ?? $s->direction);
        $partnerName = $partner?->first_name ?? 'Partner';

        $transfers = $this->settlementTransfers($resolved, $direction, $amount, $partner, $partnerName);

        if ($direction === 'multi' || count($transfers) > 1) {
            $parts = array_map(
                fn (array $t) => $t['from_name'].' → '.$t['to_name'].': '
                    .number_format($t['amount'], floor($t['amount']) === $t['amount'] ? 0 : 2, ',', ' ')
                    .' Ft',
                $transfers,
            );
            $summary = 'Rezsi elszámolás rendezve: '.implode('; ', $parts).'.';
        } else {
            $summary = match ($direction) {
                'partner_pays_household' => "{$partnerName} {$amount} Ft-ot fizetett neked (rezsi tartozás rendezve).",
                default => "Te fizettél {$partnerName} felé {$amount} Ft-ot (rezsi tartozás rendezve).",
            };
        }

        return [
            'id' => $s->id,
            'year' => $s->year,
            'month' => $s->month,
            'amount' => $amount,
            'direction' => $direction,
            'transfers' => $transfers,
            'settledAt' => $s->settled_at->format('Y-m-d'),
            'transactionId' => $s->transaction_id,
            'partnerName' => $partnerName,
            'summary' => $summary,
        ];
    }

    /**
     * Settling transfers stored on the settlement; legacy settlements
     * (amount + direction only) synthesize the single partner transfer.
     */
    private function settlementTransfers(array $resolved, string $direction, float $amount, ?User $partner, string $partnerName): array
    {
        $stored = $resolved['transfers'] ?? null;
        if (is_array($stored) && $stored !== []) {
            return array_values(array_map(function (array $t) {
                $fromUserId = isset($t['from_user_id']) ? (int) $t['from_user_id'] : null;
                $toUserId = isset($t['to_user_id']) ? (int) $t['to_user_id'] : null;
                $fromName = (string) ($t['from_name'] ?? '');
                $toName = (string) ($t['to_name'] ?? '');

                return [
                    // Settlements recorded before group participants
                    // have no participant ids; derive them from the
                    // user id / pseudo side name.
                    'from_participant_id' => isset($t['from_participant_id'])
                        ? (string) $t['from_participant_id']
                        : self::legacyParticipantId($fromUserId, $fromName),
                    'from_user_id' => $fromUserId,
                    'from_name' => $fromName,
                    'to_participant_id' => isset($t['to_participant_id'])
                        ? (string) $t['to_participant_id']
                        : self::legacyParticipantId($toUserId, $toName),
                    'to_user_id' => $toUserId,
                    'to_name' => $toName,
                    'amount' => round((float) ($t['amount'] ?? 0), 2),
                ];
            }, array_filter($stored, 'is_array')));
        }

        $partnerId = $partner !== null ? (int) $partner->id : null;
        $partnerParticipantId = $partnerId !== null ? 'u'.$partnerId : 'partner';
        if ($direction === 'partner_pays_household') {
            return [[
                'from_participant_id' => $partnerParticipantId,
                'from_user_id' => $partnerId,
                'from_name' => $partnerName,
                'to_participant_id' => 'household',
                'to_user_id' => null,
                'to_name' => 'Háztartás',
                'amount' => round($amount, 2),
            ]];
        }

        return [[
            'from_participant_id' => 'household',
            'from_user_id' => null,
            'from_name' => 'Háztartás',
            'to_participant_id' => $partnerParticipantId,
            'to_user_id' => $partnerId,
            'to_name' => $partnerName,
            'amount' => round($amount, 2),
        ]];
    }

    private static function legacyParticipantId(?int $userId, string $name): string
    {
        if ($userId !== null) {
            return 'u'.$userId;
        }

        return $name === 'Partner' ? 'partner' : 'household';
    }

    public function payloadForHousehold(int $householdId, Household $household): array
    {
        $partner = $household->utilitySplitPartner;

        $bills = Utility::where('household_id', $householdId)
            ->orderBy('due_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->filter(fn (Utility $u) => ! UtilityBalanceService::isLegacySettlementBill($u, $household, $this->crypto))
            ->map(fn (Utility $u) => $this->crypto->formatUtility($u, $household))
            ->values();

        $settlements = UtilitySettlement::where('household_id', $householdId)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get()
            ->map(fn (UtilitySettlement $s) => $this->formatSettlement($s, $household, $partner))
            ->values();

        return [
            'bills' => $bills,
            'settlements' => $settlements,
        ];
    }

    public function create(Household $household, array $validated): array
    {
        if (stripos($validated['type'], 'kiegyenlít') !== false) {
            throw new \InvalidArgumentException('Az elszámolást a „Tartozás rendezése” gombbal rögzítsd, ne új rezsi sorral.');
        }

        $payer = $this->resolvePayer($household, $validated);

        // Participant snapshot: an explicit list wins, otherwise the
        // household default at creation time (when the split is on).
        // An explicit legacy ratio moves the partner's percent inside
        // the snapshot so both always agree.
        $participants = array_key_exists('splitParticipants', $validated)
            && $validated['splitParticipants'] !== null
            ? $this->validateSplitParticipants($household, $validated['splitParticipants'])
            : null;
        if ($participants === null && $household->utility_split_enabled) {
            $participants = $this->defaultBillParticipants($household);
            $partnerId = $household->utility_split_partner_id !== null
                ? (int) $household->utility_split_partner_id
                : null;
            if ($participants !== null
                && isset($validated['partnerSharePercent'])
                && UtilitySplitParticipants::contains($participants, $partnerId, 'userId')) {
                $participants = UtilitySplitParticipants::withParticipantPercent(
                    $participants,
                    $partnerId,
                    UtilitySplit::normalizePartnerSharePercent($validated['partnerSharePercent']),
                    'userId',
                );
            }
        }

        // Private cost bearer: a person or a group snapshot, never
        // both — a group sent alongside wins and clears the person.
        $privateOwnerParticipant = $this->validatePrivateOwnerParticipant(
            $household,
            $validated['privateOwnerParticipant'] ?? null,
        );
        $privateOwnerUserId = $privateOwnerParticipant !== null
            ? null
            : $this->validatePrivateOwner($household, $validated['privateOwnerUserId'] ?? null);

        $u = new Utility([
            'household_id' => $household->id,
            'due_date' => $validated['dueDate'],
            'paid_date' => $validated['paidDate'] ?? null,
        ]);
        $this->crypto->persistUtility($u, $household, [
            'type' => $validated['type'],
            'total' => (float) $validated['total'],
            // Legacy input values are accepted but stored generically.
            'paid_by' => $payer['paid_by'],
            'paidByUserId' => $payer['paidByUserId'],
            'split_rule' => UtilitySplit::normalizeSplitRule($validated['splitRule'] ?? null),
            // Snapshot the ratio on the bill: the partner's percent in
            // the participant snapshot, else an explicit value, else
            // the household default. Later default changes never
            // rewrite this bill.
            'partnerSharePercent' => $this->snapshotPartnerPercent(
                $household,
                $participants,
                $validated['partnerSharePercent'] ?? null,
            ),
            'splitParticipants' => $participants,
            'privateOwnerUserId' => $privateOwnerUserId,
            'privateOwnerParticipant' => $privateOwnerParticipant,
        ]);
        $u->save();

        return $this->crypto->formatUtility($u, $household);
    }

    public function update(Household $household, int|string $id, array $input): array
    {
        $u = Utility::where('household_id', $household->id)->findOrFail($id);

        if (UtilityBalanceService::isLegacySettlementBill($u, $household, $this->crypto)) {
            throw new \InvalidArgumentException('Régi elszámolás-sor — töröld, majd használd a „Tartozás rendezése” gombot.');
        }

        $sensitive = $this->crypto->utilityResolved($u, $household);

        if (array_key_exists('type', $input)) {
            if (stripos($input['type'], 'kiegyenlít') !== false) {
                throw new \InvalidArgumentException('Az elszámolást a „Tartozás rendezése” gombbal rögzítsd.');
            }
            $sensitive['type'] = $input['type'];
        }
        if (array_key_exists('total', $input)) {
            $sensitive['total'] = (float) $input['total'];
        }
        if (array_key_exists('splitRule', $input)) {
            $sensitive['split_rule'] = UtilitySplit::normalizeSplitRule(
                $input['splitRule'] !== null ? (string) $input['splitRule'] : null,
            );
        }
        if (array_key_exists('paidBy', $input) || array_key_exists('paidByUserId', $input)) {
            $payer = $this->resolvePayer($household, $input);
            $sensitive['paid_by'] = $payer['paid_by'];
            $sensitive['paidByUserId'] = $payer['paidByUserId'];
        }
        if (array_key_exists('splitParticipants', $input)) {
            // Explicit null resets the bill to the household default
            // participants; an explicit list is validated as-is. The
            // legacy ratio follows the partner's percent in the new
            // snapshot (participants win over a ratio sent alongside).
            $sensitive['splitParticipants'] = $input['splitParticipants'] !== null
                ? $this->validateSplitParticipants($household, $input['splitParticipants'])
                : ($household->utility_split_enabled
                    ? $this->defaultBillParticipants($household)
                    : null);
            $sensitive['partnerSharePercent'] = $this->snapshotPartnerPercent(
                $household,
                $sensitive['splitParticipants'],
                null,
            );
        } elseif (array_key_exists('partnerSharePercent', $input)) {
            // Explicit null resets the bill to the household default.
            $sensitive['partnerSharePercent'] = $input['partnerSharePercent'] !== null
                ? UtilitySplit::normalizePartnerSharePercent($input['partnerSharePercent'])
                : $household->utilityPartnerSharePercent();
            // Keep an existing participant snapshot in agreement: move
            // the partner's percent, scale the other participants.
            $partnerId = $household->utility_split_partner_id !== null
                ? (int) $household->utility_split_partner_id
                : null;
            $existingParticipants = $sensitive['splitParticipants'] ?? null;
            if (is_array($existingParticipants)
                && UtilitySplitParticipants::contains($existingParticipants, $partnerId, 'userId')) {
                $sensitive['splitParticipants'] = UtilitySplitParticipants::withParticipantPercent(
                    $existingParticipants,
                    $partnerId,
                    $sensitive['partnerSharePercent'],
                    'userId',
                );
            }
        }
        if (array_key_exists('privateOwnerParticipant', $input)
            && $input['privateOwnerParticipant'] !== null) {
            // A group bearer replaces any person bearer.
            $sensitive['privateOwnerParticipant'] = $this->validatePrivateOwnerParticipant(
                $household,
                $input['privateOwnerParticipant'],
            );
            $sensitive['privateOwnerUserId'] = null;
        } elseif (array_key_exists('privateOwnerUserId', $input)) {
            $sensitive['privateOwnerUserId'] = $this->validatePrivateOwner(
                $household,
                $input['privateOwnerUserId'],
            );
            if ($sensitive['privateOwnerUserId'] !== null) {
                $sensitive['privateOwnerParticipant'] = null;
            } elseif (array_key_exists('privateOwnerParticipant', $input)) {
                $sensitive['privateOwnerParticipant'] = null;
            }
        } elseif (array_key_exists('privateOwnerParticipant', $input)) {
            $sensitive['privateOwnerParticipant'] = null;
        } elseif (array_key_exists('splitRule', $input)
            && UtilitySplit::normalizeSplitRule(
                $input['splitRule'] !== null ? (string) $input['splitRule'] : null,
            ) === UtilitySplit::RULE_SHARED) {
            // Switching back to shared drops a stale private owner.
            $sensitive['privateOwnerUserId'] = null;
            $sensitive['privateOwnerParticipant'] = null;
        }
        if (array_key_exists('dueDate', $input)) {
            $u->due_date = $input['dueDate'];
        }
        if (array_key_exists('paidDate', $input)) {
            $u->paid_date = $input['paidDate'];
        }

        $this->crypto->persistUtility($u, $household, $sensitive);
        $u->save();

        return $this->crypto->formatUtility($u, $household);
    }

    /** @return array<int, int> */
    private function memberIds(Household $household): array
    {
        return User::query()
            ->where('household_id', $household->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return array<int, int> */
    private function partialIds(Household $household): array
    {
        return User::query()
            ->where('household_id', $household->id)
            ->where('role', HouseholdRole::PARTIAL)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Validate an explicit bill participant list (person
     * [{userId, percent}] and/or group [{id, name, memberUserIds,
     * percent}] entries, same-household members, no member twice,
     * partial members never in a group, summing to exactly 100; a
     * single participant at 100% is allowed).
     */
    private function validateSplitParticipants(Household $household, mixed $value): array
    {
        $validated = UtilitySplitParticipants::validate(
            $value,
            $this->memberIds($household),
            1,
            'userId',
            $this->partialIds($household),
        );
        if ($validated['error'] !== null) {
            throw new \InvalidArgumentException($validated['error']);
        }

        return $validated['participants'];
    }

    /**
     * Validate a private-cost group bearer snapshot
     * ({id, name, memberUserIds}); null/empty means no group bearer.
     */
    private function validatePrivateOwnerParticipant(Household $household, mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        $validated = UtilitySplitParticipants::validatePrivateOwnerParticipant(
            $value,
            $this->memberIds($household),
            $this->partialIds($household),
        );
        if ($validated['error'] !== null) {
            throw new \InvalidArgumentException($validated['error']);
        }

        return $validated['participant'];
    }

    private function validatePrivateOwner(Household $household, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $ownerId = (int) $value;
        if (! in_array($ownerId, $this->memberIds($household), true)) {
            throw new \InvalidArgumentException('A kiválasztott tulajdonos nem része ennek a háztartásnak.');
        }

        return $ownerId;
    }

    /** Household default participants in bill snapshot format, if any. */
    private function defaultBillParticipants(Household $household): ?array
    {
        $participants = $household->utilitySplitParticipants();

        return $participants !== []
            ? UtilitySplitParticipants::toBillFormat($participants)
            : null;
    }

    /**
     * Legacy ratio stored alongside a participant snapshot: the
     * partner's percent in the snapshot when present, else the
     * explicit ratio, else the household default.
     */
    private function snapshotPartnerPercent(Household $household, ?array $participants, mixed $explicitRatio): int|float
    {
        $partnerId = $household->utility_split_partner_id !== null
            ? (int) $household->utility_split_partner_id
            : null;
        $partnerPercent = $participants !== null
            ? UtilitySplitParticipants::percentFor($participants, $partnerId, 'userId')
            : null;
        if ($partnerPercent !== null) {
            return $partnerPercent;
        }

        return $explicitRatio !== null
            ? UtilitySplit::normalizePartnerSharePercent($explicitRatio)
            : $household->utilityPartnerSharePercent();
    }

    /**
     * Resolve who paid from the input. A payer person
     * (paidByUserId, a same-household member) wins and the side is
     * derived from it server-side: the utility-split partner pays as
     * the partner side, anyone else as the household side. Without a
     * person, the legacy paidBy side alone is accepted and no person
     * is stored; clearing the payer clears both.
     *
     * @return array{paid_by: ?string, paidByUserId: ?int}
     */
    private function resolvePayer(Household $household, array $input): array
    {
        $payerUserId = $input['paidByUserId'] ?? null;

        if ($payerUserId !== null && $payerUserId !== '') {
            $payerUserId = (int) $payerUserId;
            $isMember = User::query()
                ->where('household_id', $household->id)
                ->whereKey($payerUserId)
                ->exists();
            if (! $isMember) {
                throw new \InvalidArgumentException('A kiválasztott fizető nem része ennek a háztartásnak.');
            }

            return [
                'paid_by' => UtilitySplit::sideForPayerUserId(
                    $payerUserId,
                    $household->utility_split_partner_id !== null
                        ? (int) $household->utility_split_partner_id
                        : null,
                ),
                'paidByUserId' => $payerUserId,
            ];
        }

        return [
            'paid_by' => UtilitySplit::normalizePaidBy(
                isset($input['paidBy']) && $input['paidBy'] !== null
                    ? (string) $input['paidBy']
                    : null,
            ),
            'paidByUserId' => null,
        ];
    }

    public function delete(int $householdId, int|string $id): void
    {
        Utility::where('household_id', $householdId)->findOrFail($id)->delete();
    }

    public function settleMonth(Household $household, User $user, array $validated): array
    {
        // Double-click / concurrent submit guard: the whole settlement
        // (transaction row + manual balance adjustment + settlement row)
        // is atomic and serialized on the household row. Previously a
        // second submit passed the exists() check, created a second
        // transaction and adjusted the balance again before the unique
        // key on utility_settlements finally rejected it.
        return DB::transaction(function () use ($household, $user, $validated) {
            Household::query()->whereKey($household->id)->lockForUpdate()->first();

            return $this->settleMonthLocked($household, $user, $validated);
        });
    }

    private function settleMonthLocked(Household $household, User $user, array $validated): array
    {
        if (! $household->utility_split_enabled) {
            throw new \InvalidArgumentException('A rezsi megosztás nincs bekapcsolva.');
        }

        if (! AccessControl::canUseFeature($user, 'utility_split')) {
            throw new \InvalidArgumentException(AccessControl::featureAccessDeniedMessage('utility_split'));
        }

        $exists = UtilitySettlement::where('household_id', $household->id)
            ->where('year', $validated['year'])
            ->where('month', $validated['month'])
            ->exists();

        if ($exists) {
            throw new \InvalidArgumentException('Erre a hónapra már rögzítve van elszámolás.');
        }

        $monthStr = $validated['year'].'-'.str_pad((string) $validated['month'], 2, '0', STR_PAD_LEFT);

        $monthBills = Utility::where('household_id', $household->id)
            ->where('due_date', 'like', $monthStr.'%')
            ->get()
            ->filter(fn (Utility $u) => ! UtilityBalanceService::isLegacySettlementBill($u, $household, $this->crypto));

        $ledger = $this->balance->multiLedger($monthBills, $household, $this->crypto);
        $transfers = $ledger['transfers'];

        if ($transfers === []) {
            throw new \InvalidArgumentException('Nincs elszámolandó tartozás ebben a hónapban.');
        }

        $this->cipher->ensureCipherKey($household);

        $partner = $household->utilitySplitPartner;
        $partnerId = $household->utility_split_partner_id !== null
            ? (int) $household->utility_split_partner_id
            : null;
        $partnerName = $partner?->first_name ?? 'Partner';
        $settledAt = now()->format('Y-m-d');
        $dueDate = MonthDates::shiftToMonth($settledAt, (int) $validated['year'], (int) $validated['month']);
        $amount = round(array_sum(array_column($transfers, 'amount')), 2);

        // Legacy direction for a single partner transfer; anything
        // else (several transfers, or none involving the partner) is
        // a multi settlement.
        $direction = 'multi';
        if (count($transfers) === 1) {
            if ($partnerId !== null && $transfers[0]['from_user_id'] === $partnerId) {
                $direction = 'partner_pays_household';
            } elseif ($partnerId !== null && $transfers[0]['to_user_id'] === $partnerId) {
                $direction = 'household_pays_partner';
            } elseif ($partnerId === null && $transfers[0]['from_name'] === 'Partner') {
                // Legacy enabled-without-partner month: the pseudo
                // partner side settles like the old two-side split.
                $direction = 'partner_pays_household';
            } elseif ($partnerId === null && $transfers[0]['to_name'] === 'Partner') {
                $direction = 'household_pays_partner';
            }
        }

        // Only money crossing the partial-member boundary enters or
        // leaves the shared wallet: a partial member paying in is
        // income, paying a partial member out is an expense. Transfers
        // between full members are internal and create no transaction.
        $partialUsers = User::query()
            ->where('household_id', $household->id)
            ->where('role', HouseholdRole::PARTIAL)
            ->get();
        $partialIds = $partialUsers->pluck('id')->map(fn ($id) => (int) $id)->all();

        $boundaryAmount = 0.0;
        foreach ($transfers as $transfer) {
            $fromPartial = $transfer['from_user_id'] !== null
                && in_array($transfer['from_user_id'], $partialIds, true);
            $toPartial = $transfer['to_user_id'] !== null
                && in_array($transfer['to_user_id'], $partialIds, true);
            if ($fromPartial && ! $toPartial) {
                $boundaryAmount += $transfer['amount'];
            } elseif (! $fromPartial && $toPartial) {
                $boundaryAmount -= $transfer['amount'];
            }
        }
        $boundaryAmount = round($boundaryAmount, 2);

        if ($boundaryAmount == 0.0 && $partialIds === [] && $direction !== 'multi'
            && $this->isLegacyStyleMonth($monthBills, $household)) {
            // Legacy two-side month with a full-member partner: keep
            // the historical wallet transaction and balance adjustment.
            $boundaryAmount = $direction === 'partner_pays_household' ? $amount : -$amount;
        }

        $transaction = null;
        if ($boundaryAmount != 0.0) {
            $sharedWallet = $this->wallets->ensureSharedWallet($household);
            $boundaryName = $partialUsers->first()?->first_name ?? $partnerName;
            $description = $boundaryAmount > 0
                ? "Rezsi elszámolás – {$boundaryName} befizette"
                : "Rezsi elszámolás – {$boundaryName} felé kifizetve";

            $transaction = new Transaction([
                'household_id' => $household->id,
                'wallet_id' => $sharedWallet->id,
                'user_id' => $user->id,
                'type' => $boundaryAmount > 0 ? 'income' : 'expense',
                'due_date' => $dueDate,
                'paid_date' => $settledAt,
                'is_budget' => false,
                'is_reserve' => false,
            ]);

            $this->sensitive->persistSensitive($transaction, $household, [
                'description' => $description,
                'category' => 'Rezsi elszámolás',
                'amount' => abs($boundaryAmount),
                'subItems' => [],
            ]);
            $transaction->save();

            $this->crypto->adjustManualBalance($household, $boundaryAmount);
        }

        Utility::where('household_id', $household->id)
            ->where('due_date', 'like', $monthStr.'%')
            ->get()
            ->each(function (Utility $u) use ($household) {
                if (UtilityBalanceService::isLegacySettlementBill($u, $household, $this->crypto)) {
                    $u->delete();
                }
            });

        $settlement = new UtilitySettlement([
            'household_id' => $household->id,
            'year' => $validated['year'],
            'month' => $validated['month'],
            'settled_at' => $settledAt,
            'transaction_id' => $transaction?->id,
        ]);
        $this->crypto->persistSettlement($settlement, $household, [
            'amount' => $amount,
            'direction' => $direction,
            'transfers' => $transfers,
            // Signed wallet effect, so unsettling reverses exactly
            // what settling applied (zero for internal transfers).
            'boundary_amount' => $boundaryAmount,
        ]);
        $settlement->save();

        $household->refresh();

        return [
            'message' => 'Elszámolás rögzítve.',
            'settlement' => $this->formatSettlement($settlement, $household, $partner),
            'manual_balance' => $this->crypto->resolvedManualBalance($household),
            ...$this->payloadForHousehold($household->id, $household->fresh()->load('utilitySplitPartner')),
        ];
    }

    /**
     * A month with no multi-participant bill (no snapshot over two
     * people, no group participant, no private owner) settles exactly
     * like the legacy two-side split did.
     */
    private function isLegacyStyleMonth($monthBills, Household $household): bool
    {
        foreach ($monthBills as $bill) {
            $resolved = $this->crypto->utilityResolved($bill, $household);
            if (! empty($resolved['privateOwnerUserId'])
                || ! empty($resolved['privateOwnerParticipant'])) {
                return false;
            }
            $participants = $resolved['splitParticipants'] ?? null;
            if (is_array($participants)
                && (count($participants) > 2 || UtilitySplitParticipants::hasGroup($participants))) {
                return false;
            }
        }

        return true;
    }

    public function unsettleMonth(Household $household, array $validated): array
    {
        return DB::transaction(function () use ($household, $validated) {
            Household::query()->whereKey($household->id)->lockForUpdate()->first();

            return $this->unsettleMonthLocked($household, $validated);
        });
    }

    private function unsettleMonthLocked(Household $household, array $validated): array
    {
        $settlement = UtilitySettlement::where('household_id', $household->id)
            ->where('year', $validated['year'])
            ->where('month', $validated['month'])
            ->first();

        if (! $settlement) {
            throw new \RuntimeException('Erre a hónapra nincs rögzített elszámolás.');
        }

        $this->settlements->revert($settlement, $household, true);
        $household->refresh();

        return [
            'message' => 'Elszámolás visszavonva.',
            'manual_balance' => $this->crypto->resolvedManualBalance($household),
            ...$this->payloadForHousehold($household->id, $household->fresh()->load('utilitySplitPartner')),
        ];
    }

    public function cloneMonth(Household $household, int $month, int $year): array
    {
        $householdId = $household->id;

        $prevMonth = $month - 1;
        $prevYear = $year;
        if ($prevMonth === 0) {
            $prevMonth = 12;
            $prevYear--;
        }

        $prevMonthStr = $prevYear.'-'.str_pad((string) $prevMonth, 2, '0', STR_PAD_LEFT);
        $targetMonthStr = $year.'-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT);

        $toClone = Utility::where('household_id', $householdId)
            ->where('due_date', 'like', $prevMonthStr.'%')
            ->get()
            ->filter(fn (Utility $u) => ! UtilityBalanceService::isLegacySettlementBill($u, $household, $this->crypto));

        $created = 0;
        foreach ($toClone as $bill) {
            $newDate = MonthDates::shiftToMonth($bill->due_date, $year, $month);
            $source = $this->crypto->utilityResolved($bill, $household);

            $exists = Utility::where('household_id', $householdId)
                ->where('due_date', 'like', $targetMonthStr.'%')
                ->get()
                ->contains(fn (Utility $u) => ($this->crypto->utilityResolved($u, $household)['type'] ?? '') === ($source['type'] ?? ''));

            if ($exists) {
                continue;
            }

            $u = new Utility([
                'household_id' => $householdId,
                'due_date' => $newDate,
                'paid_date' => null,
            ]);
            $this->crypto->persistUtility($u, $household, [
                'type' => $source['type'],
                'total' => (float) ($source['total'] ?? 0),
                'paid_by' => null,
                'paidByUserId' => null,
                // Cloning a legacy bill writes the generic split rule.
                'split_rule' => UtilitySplit::normalizeSplitRule(
                    isset($source['split_rule']) ? (string) $source['split_rule'] : null,
                ),
                // A cloned bill is a new bill: it snapshots the current
                // household default participants and ratio, not the
                // source bill's. The private owner carries over.
                'partnerSharePercent' => $this->snapshotPartnerPercent(
                    $household,
                    $this->defaultBillParticipants($household),
                    null,
                ),
                'splitParticipants' => $this->defaultBillParticipants($household),
                'privateOwnerUserId' => $source['privateOwnerUserId'] ?? null,
                'privateOwnerParticipant' => $source['privateOwnerParticipant'] ?? null,
            ]);
            $u->save();
            $created++;
        }

        $household = $household->fresh()->load('utilitySplitPartner');

        return [
            'message' => "{$created} tétel átmásolva.",
            ...$this->payloadForHousehold($householdId, $household),
        ];
    }
}
