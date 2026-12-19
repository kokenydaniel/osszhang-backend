<?php

namespace App\Services\Formatters;

use App\Models\Household;
use App\Models\Utility;
use App\Models\UtilitySettlement;
use App\Support\UtilitiesSettings;
use App\Support\UtilityAgentFields;
use App\Support\UtilitySplit;
use App\Support\UtilitySplitParticipants;

class UtilityRecordFormatter extends AbstractEncryptedRecordFormatter
{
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
            'documentExtractionId' => isset($u->utility_document_extraction_id)
                ? (int) $u->utility_document_extraction_id
                : null,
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
