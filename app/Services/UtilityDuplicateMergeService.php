<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Household;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilityBillMerge;
use App\Models\UtilityDocumentExtraction;
use App\Support\UtilityAgentFields;
use App\Support\UtilitySplit;
use App\Support\UtilitySplitParticipants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Safe, reversible merging of a duplicate utility bill into the bill
 * the user chose to keep.
 *
 * The kept bill is the source of truth: its due date, amount, type,
 * document, meter, service, payer, paid date and split win whenever
 * it has them. Anything the kept bill lacks is filled from the
 * duplicate — most importantly the payment (paid date + payer) when
 * the kept bill is still unpaid but the duplicate was already paid,
 * and the split when the kept bill only carries the household
 * default. Merges that would silently lose data are refused: two
 * different attached documents, two different meters/services, two
 * different private owners, or bills that do not look like the same
 * bill at all (different amount, or different type with no shared
 * service/meter).
 *
 * Every merge stores both bills' full pre-merge rows and the kept
 * bill's post-merge row in a household-encrypted snapshot, so undo
 * restores the exact original state. Undo refuses when the kept
 * bill changed after the merge, because restoring the snapshot
 * would overwrite those later edits.
 */
class UtilityDuplicateMergeService
{
    /** Columns of a utility bill row captured in the merge snapshot. */
    private const BILL_COLUMNS = [
        'id', 'household_id', 'type', 'total', 'due_date', 'paid_date',
        'paid_by', 'split_rule', 'encrypted_payload',
        'utility_service_id', 'meter_id', 'utility_document_extraction_id',
        'created_at', 'updated_at',
    ];

    public function __construct(
        private readonly EncryptedRecordService $crypto,
        private readonly HouseholdCipherService $cipher,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * Merge $duplicateId into $keepId.
     *
     * @return array{bill: array, mergeId: int, duplicateId: int}
     */
    public function merge(Household $household, User $user, int $keepId, int $duplicateId): array
    {
        if ($keepId === $duplicateId) {
            throw new \InvalidArgumentException('Ugyanaz a tétel nem vonható össze önmagával.');
        }

        return DB::transaction(function () use ($household, $user, $keepId, $duplicateId) {
            // Lock both rows in id order so concurrent merges of the
            // same pair cannot deadlock. Scoped to the household: a
            // bill from another household reads as not found.
            $locked = [];
            foreach (collect([$keepId, $duplicateId])->sort()->values() as $id) {
                $locked[$id] = Utility::query()
                    ->where('household_id', $household->id)
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }
            $keep = $locked[$keepId];
            $duplicate = $locked[$duplicateId];

            foreach ([$keep, $duplicate] as $bill) {
                if (UtilityBalanceService::isLegacySettlementBill($bill, $household, $this->crypto)) {
                    throw new \InvalidArgumentException('Régi elszámolás-sor nem vonható össze rezsitétellel.');
                }
            }

            $keepResolved = $this->crypto->utilityResolved($keep, $household);
            $duplicateResolved = $this->crypto->utilityResolved($duplicate, $household);
            $this->assertSameBill($keep, $duplicate, $keepResolved, $duplicateResolved);
            $this->assertNoLinkConflicts($keep, $duplicate, $keepResolved, $duplicateResolved);

            $extractions = $this->linkedExtractions($household, $keep, $duplicate);
            // A bill can carry an older extraction link beside its
            // primary document (for example the same PDF attached
            // first without a meter, then again with the chosen
            // meter). The list only exposes the primary document,
            // so counting extraction rows here made a one-document
            // December bill look like two conflicting documents.
            // Preserve every link on the kept bill instead of
            // refusing: same-hash links are the same document, and
            // different documents both stay attached and visible
            // through the bill's document count.
            $extraction = $this->primaryExtraction($keep, $duplicate, $extractions);

            $attachments = Attachment::query()
                ->where('household_id', $household->id)
                ->where('attachable_type', $keep->getMorphClass())
                ->whereIn('attachable_id', [$keepId, $duplicateId])
                ->lockForUpdate()
                ->get();

            $snapshot = [
                'version' => 1,
                'keep' => $this->rowAttributes($keep),
                'duplicate' => $this->rowAttributes($duplicate),
                'extractionLinks' => $extractions
                    ->map(fn (UtilityDocumentExtraction $e) => [
                        'id' => (int) $e->id,
                        'utility_id' => $e->utility_id !== null ? (int) $e->utility_id : null,
                    ])
                    ->values()
                    ->all(),
                'attachments' => $attachments
                    ->map(fn (Attachment $a) => [
                        'id' => (int) $a->id,
                        'attachable_id' => (int) $a->attachable_id,
                    ])
                    ->values()
                    ->all(),
            ];

            $merged = $this->mergedPayload($household, $keep, $duplicate, $keepResolved, $duplicateResolved);

            // The kept bill's due date wins; only the payment moves
            // over when the kept bill is unpaid and the duplicate
            // was already paid.
            if (empty($keep->paid_date) && ! empty($duplicate->paid_date)) {
                $keep->paid_date = $duplicate->paid_date;
            }
            $keep->utility_service_id = $keep->utility_service_id ?? $duplicate->utility_service_id;
            $keep->meter_id = $keep->meter_id ?? $duplicate->meter_id;
            $keep->utility_document_extraction_id = $extraction?->id;

            $this->crypto->persistUtility($keep, $household, $merged);
            $keep->save();

            foreach ($extractions as $linkedExtraction) {
                if ((int) ($linkedExtraction->utility_id ?? 0) !== $keepId) {
                    $linkedExtraction->update(['utility_id' => $keepId]);
                }
            }
            foreach ($attachments as $attachment) {
                if ((int) $attachment->attachable_id === $duplicateId) {
                    $attachment->update(['attachable_id' => $keepId]);
                }
            }
            $duplicate->delete();

            $keep->refresh();
            $snapshot['postMergeKeep'] = $this->rowAttributes($keep);

            $merge = UtilityBillMerge::create([
                'household_id' => $household->id,
                'keep_utility_id' => $keepId,
                'duplicate_utility_id' => $duplicateId,
                'actor_user_id' => $user->id,
                'encrypted_snapshot' => $this->cipher->encrypt($household, $snapshot),
            ]);

            $this->audit->record(
                'utility_bill.merged',
                $user->id,
                $household->id,
                'utility_bill_merge',
                $merge->id,
                $this->auditPayload($merge, $merged['privateOwnerUserId'] ?? null),
            );

            return [
                'bill' => $this->crypto->formatUtility($keep, $household),
                'mergeId' => (int) $merge->id,
                'duplicateId' => $duplicateId,
            ];
        });
    }

    /**
     * Undo a merge, restoring both bills exactly as they were.
     *
     * @return array{bill: array, restoredBill: array, mergeId: int}
     */
    public function undo(Household $household, User $user, int $mergeId): array
    {
        return DB::transaction(function () use ($household, $user, $mergeId) {
            $merge = UtilityBillMerge::query()
                ->where('household_id', $household->id)
                ->whereKey($mergeId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($merge->undone_at !== null) {
                throw new \InvalidArgumentException('Ez az összevonás már vissza lett vonva.');
            }

            $snapshot = $this->decryptSnapshot($household, $merge);

            $keep = Utility::query()
                ->where('household_id', $household->id)
                ->whereKey($merge->keep_utility_id)
                ->lockForUpdate()
                ->first();
            if ($keep === null) {
                throw new \InvalidArgumentException(
                    'A megtartott tétel időközben törlődött, ezért az összevonás nem vonható vissza automatikusan.'
                );
            }
            if (! $this->attributesMatch($this->rowAttributes($keep), $snapshot['postMergeKeep'])) {
                throw new \InvalidArgumentException(
                    'A megtartott tétel az összevonás óta megváltozott, ezért a visszavonás felülírná a későbbi módosítást. '
                    .'Az összevonás így nem vonható vissza automatikusan.'
                );
            }
            if (Utility::query()->whereKey($merge->duplicate_utility_id)->exists()) {
                throw new \InvalidArgumentException(
                    'A duplikált tétel azonosítója időközben újra használatba került, '
                    .'ezért az eredeti tétel nem állítható vissza automatikusan.'
                );
            }

            $extractions = $this->snapshotExtractions($household, $snapshot, $keep);
            $attachments = $this->snapshotAttachments($household, $snapshot, $keep);

            // Restore the exact original rows, timestamps included,
            // so both bills come back byte for byte as they were.
            $keepAttributes = $this->snapshotRow($snapshot['keep']);
            unset($keepAttributes['id']);
            DB::table('utilities')->where('id', $keep->id)->update($keepAttributes);
            DB::table('utilities')->insert($this->snapshotRow($snapshot['duplicate']));

            foreach ($extractions as $extraction) {
                $extraction['model']->update(['utility_id' => $extraction['utility_id']]);
            }
            foreach ($attachments as $attachment) {
                $attachment['model']->update(['attachable_id' => $attachment['attachable_id']]);
            }

            $merge->undone_at = now();
            $merge->save();

            $restoredKeep = Utility::query()->whereKey($merge->keep_utility_id)->firstOrFail();
            $restoredDuplicate = Utility::query()->whereKey($merge->duplicate_utility_id)->firstOrFail();
            $keepResolved = $this->crypto->utilityResolved($restoredKeep, $household);

            $this->audit->record(
                'utility_bill.merge_undone',
                $user->id,
                $household->id,
                'utility_bill_merge',
                $merge->id,
                $this->auditPayload($merge, $keepResolved['privateOwnerUserId'] ?? null),
            );

            return [
                'bill' => $this->crypto->formatUtility($restoredKeep, $household),
                'restoredBill' => $this->crypto->formatUtility($restoredDuplicate, $household),
                'mergeId' => (int) $merge->id,
            ];
        });
    }

    /**
     * The two bills must plausibly be the same bill: same total, and
     * either the same normalized type or a shared service/meter.
     */
    private function assertSameBill(Utility $keep, Utility $duplicate, array $keepResolved, array $duplicateResolved): void
    {
        $keepTotal = (float) ($keepResolved['total'] ?? 0);
        $duplicateTotal = (float) ($duplicateResolved['total'] ?? 0);
        if (abs($keepTotal - $duplicateTotal) > 0.01) {
            throw new \InvalidArgumentException(
                'Csak azonos összegű tételek vonhatók össze duplikátumként. '
                .'Ha az egyik összeg hibás, előbb javítsd, majd próbáld újra.'
            );
        }

        $sameType = $this->normalizeType((string) ($keepResolved['type'] ?? ''))
            === $this->normalizeType((string) ($duplicateResolved['type'] ?? ''));
        $sameService = ! empty($keep->utility_service_id)
            && (int) $keep->utility_service_id === (int) ($duplicate->utility_service_id ?? 0);
        $sameMeter = ! empty($keep->meter_id)
            && (int) $keep->meter_id === (int) ($duplicate->meter_id ?? 0);

        if (! $sameType && ! $sameService && ! $sameMeter) {
            throw new \InvalidArgumentException(
                'Ez a két tétel nem tűnik ugyanannak a számlának (eltérő megnevezés, és nincs közös szerződésük vagy órájuk), '
                .'ezért nem vonhatók össze.'
            );
        }
    }

    /** Conflicts where merging would silently drop one side's data. */
    private function assertNoLinkConflicts(Utility $keep, Utility $duplicate, array $keepResolved, array $duplicateResolved): void
    {
        if (! empty($keep->utility_service_id) && ! empty($duplicate->utility_service_id)
            && (int) $keep->utility_service_id !== (int) $duplicate->utility_service_id) {
            throw new \InvalidArgumentException(
                'A két tétel két különböző szerződéshez tartozik, ezért nem vonhatók össze.'
            );
        }
        if (! empty($keep->meter_id) && ! empty($duplicate->meter_id)
            && (int) $keep->meter_id !== (int) $duplicate->meter_id) {
            throw new \InvalidArgumentException(
                'A két tétel két különböző órához tartozik, ezért nem vonhatók össze.'
            );
        }

        $keepOwner = $this->privateOwnerKey($keepResolved);
        $duplicateOwner = $this->privateOwnerKey($duplicateResolved);
        if ($keepOwner !== null && $duplicateOwner !== null && $keepOwner !== $duplicateOwner) {
            throw new \InvalidArgumentException(
                'A két tétel költsége két különböző személyt terhel, ezért nem vonhatók össze.'
            );
        }
    }

    /**
     * Primary document after the merge: the kept bill's primary
     * wins, then the duplicate's primary, then the oldest link.
     * All other links stay attached to the kept bill as well.
     */
    private function primaryExtraction(Utility $keep, Utility $duplicate, $extractions): ?UtilityDocumentExtraction
    {
        foreach ([$keep, $duplicate] as $bill) {
            if (! empty($bill->utility_document_extraction_id)) {
                $primary = $extractions->firstWhere('id', (int) $bill->utility_document_extraction_id);
                if ($primary !== null) {
                    return $primary;
                }
            }
        }

        return $extractions->sortBy('id')->first();
    }

    /**
     * Document extractions linked to either bill, by the bill's
     * document column or by the extraction's own utility link.
     *
     * @return \Illuminate\Support\Collection<int, UtilityDocumentExtraction>
     */
    private function linkedExtractions(Household $household, Utility $keep, Utility $duplicate)
    {
        $ids = UtilityDocumentExtraction::query()
            ->where('household_id', $household->id)
            ->whereIn('utility_id', [$keep->id, $duplicate->id])
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        foreach ([$keep, $duplicate] as $bill) {
            if (! empty($bill->utility_document_extraction_id)) {
                $ids[] = (int) $bill->utility_document_extraction_id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return collect();
        }

        $extractions = UtilityDocumentExtraction::query()
            ->where('household_id', $household->id)
            ->whereKey($ids)
            ->lockForUpdate()
            ->get();
        if ($extractions->count() !== count($ids)) {
            throw new \InvalidArgumentException(
                'Az egyik tételhez kapcsolt számladokumentum nem található ebben a háztartásban, '
                .'ezért az összevonás nem biztonságos.'
            );
        }

        return $extractions;
    }

    /**
     * Encrypted-payload values of the merged bill: the kept bill
     * wins, gaps are filled from the duplicate.
     */
    private function mergedPayload(Household $household, Utility $keep, Utility $duplicate, array $keepResolved, array $duplicateResolved): array
    {
        $merged = $keepResolved;

        foreach (array_keys(UtilityAgentFields::BILL_FIELDS) as $field) {
            if (($merged[$field] ?? null) === null && ($duplicateResolved[$field] ?? null) !== null) {
                $merged[$field] = $duplicateResolved[$field];
            }
        }

        // Payment: a paid duplicate pays the kept bill too (date is
        // moved by the caller, payer moves here). When both are
        // paid the kept bill's payment wins, as the user chose it;
        // a missing payer is filled from the duplicate either way.
        $keepPaid = ! empty($keep->paid_date);
        $duplicatePaid = ! empty($duplicate->paid_date);
        if ((! $keepPaid && $duplicatePaid)
            || (empty($merged['paid_by'] ?? null) && empty($merged['paidByUserId'] ?? null))) {
            $merged['paid_by'] = $duplicateResolved['paid_by'] ?? null;
            $merged['paidByUserId'] = $duplicateResolved['paidByUserId'] ?? null;
        }

        // Split: the kept bill's own split wins. Only a kept bill
        // carrying nothing but the household default takes over the
        // duplicate's recorded distribution.
        if ($this->keepSplitIsDefault($household, $keepResolved)
            && ! $this->splitEquals($keepResolved, $duplicateResolved)) {
            $merged['split_rule'] = $duplicateResolved['split_rule'] ?? UtilitySplit::RULE_SHARED;
            $merged['partnerSharePercent'] = $duplicateResolved['partnerSharePercent']
                ?? UtilitySplit::DEFAULT_PARTNER_SHARE_PERCENT;
            $merged['splitParticipants'] = $duplicateResolved['splitParticipants'] ?? null;
        }

        if ($this->privateOwnerKey($keepResolved) === null
            && $this->privateOwnerKey($duplicateResolved) !== null) {
            $merged['privateOwnerUserId'] = $duplicateResolved['privateOwnerUserId'] ?? null;
            $merged['privateOwnerParticipant'] = $duplicateResolved['privateOwnerParticipant'] ?? null;
        }

        return $merged;
    }

    /** Whether the kept bill's split is only the household default. */
    private function keepSplitIsDefault(Household $household, array $resolved): bool
    {
        if (($resolved['split_rule'] ?? UtilitySplit::RULE_SHARED) !== UtilitySplit::RULE_SHARED) {
            return false;
        }

        $participants = $resolved['splitParticipants'] ?? null;
        if ($participants === null || $participants === []) {
            return abs(
                (float) ($resolved['partnerSharePercent'] ?? UtilitySplit::DEFAULT_PARTNER_SHARE_PERCENT)
                - (float) $household->utilityPartnerSharePercent()
            ) < 0.001;
        }

        $default = $this->defaultBillParticipants($household);

        return $default !== null && $this->participantsEqual($participants, $default);
    }

    /** Household default participants in bill snapshot format, if any. */
    private function defaultBillParticipants(Household $household): ?array
    {
        $configured = $household->utilitySplitParticipants();
        if ($configured === []) {
            return null;
        }

        return UtilitySplitParticipants::canonicalizeBillParticipants(
            UtilitySplitParticipants::normalizeBill(
                UtilitySplitParticipants::toBillFormat($configured),
            ),
            $configured,
        );
    }

    private function splitEquals(array $a, array $b): bool
    {
        if (($a['split_rule'] ?? UtilitySplit::RULE_SHARED) !== ($b['split_rule'] ?? UtilitySplit::RULE_SHARED)) {
            return false;
        }
        if (abs(
            (float) ($a['partnerSharePercent'] ?? UtilitySplit::DEFAULT_PARTNER_SHARE_PERCENT)
            - (float) ($b['partnerSharePercent'] ?? UtilitySplit::DEFAULT_PARTNER_SHARE_PERCENT)
        ) >= 0.001) {
            return false;
        }

        return $this->participantsEqual($a['splitParticipants'] ?? null, $b['splitParticipants'] ?? null);
    }

    /** Participant lists compared by participant identity + percent. */
    private function participantsEqual(?array $a, ?array $b): bool
    {
        $map = function (?array $participants): array {
            $out = [];
            foreach ($participants ?? [] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $key = isset($entry['id']) && (string) $entry['id'] !== ''
                    ? 'g:'.(string) $entry['id']
                    : 'u:'.(int) ($entry['userId'] ?? $entry['user_id'] ?? 0);
                $out[$key] = ($out[$key] ?? 0.0) + (float) ($entry['percent'] ?? 0);
            }
            ksort($out);

            return $out;
        };

        $mapA = $map($a);
        $mapB = $map($b);
        if (array_keys($mapA) !== array_keys($mapB)) {
            return false;
        }
        foreach ($mapA as $key => $percent) {
            if (abs($percent - $mapB[$key]) >= 0.001) {
                return false;
            }
        }

        return true;
    }

    private function privateOwnerKey(array $resolved): ?string
    {
        $participant = $resolved['privateOwnerParticipant'] ?? null;
        if (is_array($participant) && ! empty($participant['id'])) {
            return 'g:'.(string) $participant['id'];
        }
        if (! empty($resolved['privateOwnerUserId'])) {
            return 'u:'.(int) $resolved['privateOwnerUserId'];
        }

        return null;
    }

    private function normalizeType(string $type): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($type)));

        return preg_replace('/\s+/', ' ', $ascii) ?? $ascii;
    }

    /** Full bill row as stored, every snapshot column present. */
    private function rowAttributes(Utility $bill): array
    {
        return array_merge(
            array_fill_keys(self::BILL_COLUMNS, null),
            array_intersect_key($bill->getAttributes(), array_flip(self::BILL_COLUMNS)),
        );
    }

    /** A snapshot row reduced to the known bill columns. */
    private function snapshotRow(array $row): array
    {
        return array_merge(
            array_fill_keys(self::BILL_COLUMNS, null),
            array_intersect_key($row, array_flip(self::BILL_COLUMNS)),
        );
    }

    /**
     * Whether the current kept row still equals its post-merge row
     * (updated_at aside, which the merge itself moved).
     */
    private function attributesMatch(array $current, array $postMerge): bool
    {
        foreach (self::BILL_COLUMNS as $column) {
            if ($column === 'updated_at') {
                continue;
            }
            $a = $current[$column] ?? null;
            $b = $postMerge[$column] ?? null;
            if ($a === null || $b === null) {
                if ($a !== $b) {
                    return false;
                }
                continue;
            }
            if (is_numeric($a) && is_numeric($b)) {
                if (abs((float) $a - (float) $b) >= 0.000001) {
                    return false;
                }
                continue;
            }
            if (trim((string) $a) !== trim((string) $b)) {
                return false;
            }
        }

        return true;
    }

    private function decryptSnapshot(Household $household, UtilityBillMerge $merge): array
    {
        try {
            $snapshot = $this->cipher->decrypt($household, $merge->encrypted_snapshot);
        } catch (\Throwable) {
            $snapshot = null;
        }

        if (! is_array($snapshot)
            || ! is_array($snapshot['keep'] ?? null)
            || ! is_array($snapshot['duplicate'] ?? null)
            || ! is_array($snapshot['postMergeKeep'] ?? null)
            || (int) ($snapshot['keep']['household_id'] ?? 0) !== (int) $household->id
            || (int) ($snapshot['duplicate']['household_id'] ?? 0) !== (int) $household->id) {
            throw new \InvalidArgumentException(
                'Az összevonás mentett állapota nem olvasható, ezért a visszavonás nem biztonságos.'
            );
        }

        return $snapshot;
    }

    /**
     * Extractions from the snapshot, verified to still exist and to
     * still point at the kept bill, with their original links.
     *
     * @return array<int, array{model: UtilityDocumentExtraction, utility_id: ?int}>
     */
    private function snapshotExtractions(Household $household, array $snapshot, Utility $keep): array
    {
        $links = is_array($snapshot['extractionLinks'] ?? null) ? $snapshot['extractionLinks'] : [];
        $result = [];
        $snapshotIds = [];
        foreach ($links as $link) {
            if (! is_array($link) || ! isset($link['id'])) {
                continue;
            }
            $extraction = UtilityDocumentExtraction::query()
                ->where('household_id', $household->id)
                ->whereKey((int) $link['id'])
                ->lockForUpdate()
                ->first();
            if ($extraction === null || (int) ($extraction->utility_id ?? 0) !== (int) $keep->id) {
                throw new \InvalidArgumentException(
                    'A számladokumentum kapcsolása az összevonás óta megváltozott, '
                    .'ezért a visszavonás nem biztonságos.'
                );
            }
            $snapshotIds[] = (int) $extraction->id;
            $result[] = [
                'model' => $extraction,
                'utility_id' => isset($link['utility_id']) && $link['utility_id'] !== null
                    ? (int) $link['utility_id']
                    : null,
            ];
        }

        $currentIds = UtilityDocumentExtraction::query()
            ->where('household_id', $household->id)
            ->where('utility_id', $keep->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        sort($snapshotIds);
        sort($currentIds);
        if ($snapshotIds !== $currentIds) {
            throw new \InvalidArgumentException(
                'A megtartott tételhez az összevonás óta másik számladokumentum kapcsolódott, '
                .'ezért a visszavonás nem biztonságos.'
            );
        }

        return $result;
    }

    /**
     * Attachments from the snapshot, verified to still exist on the
     * kept bill, with their original bill links.
     *
     * @return array<int, array{model: Attachment, attachable_id: int}>
     */
    private function snapshotAttachments(Household $household, array $snapshot, Utility $keep): array
    {
        $links = is_array($snapshot['attachments'] ?? null) ? $snapshot['attachments'] : [];
        $result = [];
        foreach ($links as $link) {
            if (! is_array($link) || ! isset($link['id'], $link['attachable_id'])) {
                continue;
            }
            $attachment = Attachment::query()
                ->where('household_id', $household->id)
                ->where('attachable_type', $keep->getMorphClass())
                ->whereKey((int) $link['id'])
                ->lockForUpdate()
                ->first();
            if ($attachment === null || (int) $attachment->attachable_id !== (int) $keep->id) {
                throw new \InvalidArgumentException(
                    'A tételhez csatolt dokumentum az összevonás óta megváltozott vagy törlődött, '
                    .'ezért a visszavonás nem biztonságos.'
                );
            }
            $result[] = [
                'model' => $attachment,
                'attachable_id' => (int) $link['attachable_id'],
            ];
        }

        return $result;
    }

    /** Audit payload: ids only, never amounts; private bills stay private. */
    private function auditPayload(UtilityBillMerge $merge, mixed $privateOwnerUserId): array
    {
        $payload = [
            'merge_id' => (int) $merge->id,
            'keep_utility_id' => (int) $merge->keep_utility_id,
            'duplicate_utility_id' => (int) $merge->duplicate_utility_id,
        ];
        if (! empty($privateOwnerUserId)) {
            $payload['visibility'] = 'private';
            $payload['private_owner_id'] = (int) $privateOwnerUserId;
        }

        return $payload;
    }
}
