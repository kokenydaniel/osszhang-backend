<?php

namespace App\Services\Formatters;

use App\Models\Household;
use App\Models\Utility;
use App\Models\Attachment;
use App\Models\UtilityDocumentExtraction;
use App\Models\UtilitySettlement;
use App\Support\UtilitiesSettings;
use App\Support\UtilityAgentFields;
use App\Support\UtilitySplit;
use App\Support\UtilitySplitParticipants;

class UtilityRecordFormatter extends AbstractEncryptedRecordFormatter
{
    /**
     * Per-household document index, loaded once per request so a
     * bill list does not query documents bill by bill.
     *
     * @var array<int, array{extractions: array<int, array>, attachments: array<int, array>}>|null
     */
    private ?array $documentIndex = null;

    public function utilityLegacy(Utility $u): array
    {
        return [
            'type' => (string) $u->type,
            'total' => (float) $u->total,
            'paid_by' => UtilitySplit::normalizePaidBy($u->paid_by),
            'split_rule' => UtilitySplit::normalizeSplitRule($u->split_rule),
            // Legacy column-only bills predate the ratio snapshot and
            // the payer person: they count as 50% with no person.
            'partnerSharePercent' => UtilitySplit::DEFAULT_PARTNER_SHARE_PERCENT,
            'paidByUserId' => null,
            // Legacy bills predate the participant snapshot and the
            // private owner person.
            'splitParticipants' => null,
            'privateOwnerUserId' => null,
            'privateOwnerParticipant' => null,
        ];
    }

    public function utilityResolved(Utility $u, Household $household): array
    {
        $resolved = $this->resolve($household, $u->encrypted_payload, $this->utilityLegacy($u));

        // Stored payloads may still carry legacy person-specific values;
        // every reader sees the generic form without a data migration.
        $resolved['paid_by'] = UtilitySplit::normalizePaidBy(
            isset($resolved['paid_by']) ? (string) $resolved['paid_by'] : null,
        );
        $resolved['split_rule'] = UtilitySplit::normalizeSplitRule(
            isset($resolved['split_rule']) ? (string) $resolved['split_rule'] : null,
        );
        // Effective ratio: bills stored before the snapshot existed
        // have no key and count as the 50% default.
        $resolved['partnerSharePercent'] = UtilitySplit::normalizePartnerSharePercent(
            $resolved['partnerSharePercent'] ?? $resolved['partner_share_percent'] ?? null,
        );
        unset($resolved['partner_share_percent']);
        $paidByUserId = $resolved['paidByUserId'] ?? $resolved['paid_by_user_id'] ?? null;
        $resolved['paidByUserId'] = is_numeric($paidByUserId) && (int) $paidByUserId > 0
            ? (int) $paidByUserId
            : null;
        unset($resolved['paid_by_user_id']);
        // Participant snapshot ([{userId, percent}] summing to 100);
        // legacy bills have none and keep the two-side calculation.
        // The configured participant list is the single source: a
        // snapshot person who belongs to a configured group reads as
        // that group, so no reader ever sees a separate participant
        // row for a group member. Only a stored list can contain a
        // group (the derived two-person default never does).
        $configuredParticipants = UtilitiesSettings::resolve(
            $household->utilities_settings,
        )['split_participants'];
        $resolved['splitParticipants'] = UtilitySplitParticipants::canonicalizeBillParticipants(
            UtilitySplitParticipants::normalizeBill(
                $resolved['splitParticipants'] ?? $resolved['split_participants'] ?? null,
            ),
            $configuredParticipants,
        );
        unset($resolved['split_participants']);
        $privateOwnerUserId = $resolved['privateOwnerUserId'] ?? $resolved['private_owner_user_id'] ?? null;
        $resolved['privateOwnerUserId'] = is_numeric($privateOwnerUserId) && (int) $privateOwnerUserId > 0
            ? (int) $privateOwnerUserId
            : null;
        unset($resolved['private_owner_user_id']);
        // Private cost borne by a group snapshot ({id, name,
        // memberUserIds}); legacy bills have none.
        $resolved['privateOwnerParticipant'] = UtilitySplitParticipants::canonicalizePrivateOwnerParticipant(
            UtilitySplitParticipants::normalizePrivateOwnerParticipant(
                $resolved['privateOwnerParticipant'] ?? $resolved['private_owner_participant'] ?? null,
            ),
            $configuredParticipants,
        );
        unset($resolved['private_owner_participant']);
        // Unified utilities fields (period/consumption/tariff breakdown);
        // legacy bills have none of these keys and read as null.
        $resolved = [...$resolved, ...UtilityAgentFields::normalizeBillFields($resolved)];

        return $resolved;
    }

    public function persistUtility(Utility $u, Household $household, array $sensitive): void
    {
        // Writes always store the generic form, whatever the caller sent.
        $sensitive['paid_by'] = UtilitySplit::normalizePaidBy(
            isset($sensitive['paid_by']) ? (string) $sensitive['paid_by'] : null,
        );
        $sensitive['split_rule'] = UtilitySplit::normalizeSplitRule(
            isset($sensitive['split_rule']) ? (string) $sensitive['split_rule'] : null,
        );
        $sensitive['partnerSharePercent'] = UtilitySplit::normalizePartnerSharePercent(
            $sensitive['partnerSharePercent'] ?? $sensitive['partner_share_percent'] ?? null,
        );
        unset($sensitive['partner_share_percent']);
        $paidByUserId = $sensitive['paidByUserId'] ?? $sensitive['paid_by_user_id'] ?? null;
        $sensitive['paidByUserId'] = is_numeric($paidByUserId) && (int) $paidByUserId > 0
            ? (int) $paidByUserId
            : null;
        unset($sensitive['paid_by_user_id']);
        $sensitive['splitParticipants'] = UtilitySplitParticipants::normalizeBill(
            $sensitive['splitParticipants'] ?? $sensitive['split_participants'] ?? null,
        );
        unset($sensitive['split_participants']);
        $privateOwnerUserId = $sensitive['privateOwnerUserId'] ?? $sensitive['private_owner_user_id'] ?? null;
        $sensitive['privateOwnerUserId'] = is_numeric($privateOwnerUserId) && (int) $privateOwnerUserId > 0
            ? (int) $privateOwnerUserId
            : null;
        unset($sensitive['private_owner_user_id']);
        // Private cost borne by a group snapshot ({id, name,
        // memberUserIds}); legacy bills have none.
        $sensitive['privateOwnerParticipant'] = UtilitySplitParticipants::normalizePrivateOwnerParticipant(
            $sensitive['privateOwnerParticipant'] ?? $sensitive['private_owner_participant'] ?? null,
        );
        unset($sensitive['private_owner_participant']);
        $sensitive = [...$sensitive, ...UtilityAgentFields::normalizeBillFields($sensitive)];

        $this->persist($household, $u, $sensitive, [
            'type' => '—',
            'total' => 0,
            'paid_by' => null,
            'split_rule' => UtilitySplit::RULE_SHARED,
        ]);
    }

    public function formatUtility(Utility $u, Household $household): array
    {
        $s = $this->utilityResolved($u, $household);
        $documents = $this->billDocuments($u, $household);

        return [
            'id' => $u->id,
            'type' => (string) ($s['type'] ?? ''),
            'total' => (float) ($s['total'] ?? 0),
            'dueDate' => $u->due_date,
            'paidDate' => $u->paid_date,
            'paidBy' => UtilitySplit::normalizePaidBy(
                isset($s['paid_by']) ? (string) $s['paid_by'] : null,
            ),
            'splitRule' => UtilitySplit::normalizeSplitRule(
                isset($s['split_rule']) ? (string) $s['split_rule'] : null,
            ),
            'paidByUserId' => $s['paidByUserId'] ?? null,
            'partnerSharePercent' => $s['partnerSharePercent']
                ?? UtilitySplit::DEFAULT_PARTNER_SHARE_PERCENT,
            'splitParticipants' => $s['splitParticipants'] ?? null,
            'privateOwnerUserId' => $s['privateOwnerUserId'] ?? null,
            'privateOwnerParticipant' => $s['privateOwnerParticipant'] ?? null,
            // Link ids are plain columns; the rest of the unified
            // fields come from the encrypted payload (null on legacy).
            'serviceId' => isset($u->utility_service_id) ? (int) $u->utility_service_id : null,
            'meterId' => isset($u->meter_id) ? (int) $u->meter_id : null,
            ...UtilityAgentFields::normalizeBillFields($s),
            // Primary document plus every linked document. A bill
            // can carry an older hidden extraction link beside the
            // primary one; the merge check sees all of them, so the
            // display must too. Same content hash counts once.
            'documentExtractionId' => $documents['primaryId'],
            'documentExtractionIds' => $documents['extractionIds'],
            'documentCount' => $documents['count'],
        ];
    }

    /**
     * Documents linked to a bill by its primary column, by an
     * extraction's own bill link, or by a plain attachment.
     *
     * @return array{primaryId: ?int, extractionIds: int[], count: int}
     */
    private function billDocuments(Utility $u, Household $household): array
    {
        $index = $this->documentIndex($household);
        $primaryId = isset($u->utility_document_extraction_id)
            ? (int) $u->utility_document_extraction_id
            : null;

        $extractions = [];
        foreach ($index['extractions'] as $extraction) {
            if ($extraction['utility_id'] === (int) $u->id || $extraction['id'] === $primaryId) {
                $extractions[$extraction['id']] = $extraction;
            }
        }
        if ($primaryId !== null && ! isset($extractions[$primaryId])) {
            // Stale or foreign primary link: do not claim a document
            // the merge check would not find in this household.
            $primaryId = null;
        }
        if ($primaryId === null && $extractions !== []) {
            $primaryId = min(array_keys($extractions));
        }

        $identities = [];
        foreach ($extractions as $extraction) {
            $identities[$extraction['content_hash'] !== ''
                ? 'hash:'.$extraction['content_hash']
                : 'extraction:'.$extraction['id']] = true;
        }
        $referencedAttachments = array_filter(array_column($extractions, 'attachment_id'));
        foreach ($index['attachments'] as $attachment) {
            if ($attachment['attachable_id'] === (int) $u->id
                && ! in_array($attachment['id'], $referencedAttachments, true)) {
                $identities['attachment:'.$attachment['id']] = true;
            }
        }

        $extractionIds = array_map('intval', array_keys($extractions));
        sort($extractionIds);

        return [
            'primaryId' => $primaryId,
            'extractionIds' => $extractionIds,
            'count' => count($identities),
        ];
    }

    /** @return array{extractions: array<int, array>, attachments: array<int, array>} */
    private function documentIndex(Household $household): array
    {
        if (isset($this->documentIndex[$household->id])) {
            return $this->documentIndex[$household->id];
        }

        $extractions = UtilityDocumentExtraction::query()
            ->where('household_id', $household->id)
            ->get(['id', 'utility_id', 'attachment_id', 'content_hash'])
            ->map(fn (UtilityDocumentExtraction $e) => [
                'id' => (int) $e->id,
                'utility_id' => $e->utility_id !== null ? (int) $e->utility_id : null,
                'attachment_id' => $e->attachment_id !== null ? (int) $e->attachment_id : null,
                'content_hash' => (string) ($e->content_hash ?? ''),
            ])
            ->all();
        $attachments = Attachment::query()
            ->where('household_id', $household->id)
            ->where('attachable_type', (new Utility)->getMorphClass())
            ->get(['id', 'attachable_id'])
            ->map(fn (Attachment $a) => [
                'id' => (int) $a->id,
                'attachable_id' => (int) $a->attachable_id,
            ])
            ->all();

        return $this->documentIndex[$household->id] = [
            'extractions' => $extractions,
            'attachments' => $attachments,
        ];
    }

    public function settlementLegacy(UtilitySettlement $s): array
    {
        return [
            'amount' => (float) $s->amount,
            'direction' => (string) $s->direction,
        ];
    }

    public function settlementResolved(UtilitySettlement $s, Household $household): array
    {
        return $this->resolve($household, $s->encrypted_payload, $this->settlementLegacy($s));
    }

    public function persistSettlement(UtilitySettlement $s, Household $household, array $sensitive): void
    {
        $this->persist($household, $s, $sensitive, [
            'amount' => 0,
            'direction' => $sensitive['direction'] ?? 'partner_pays_household',
        ]);
    }
}
