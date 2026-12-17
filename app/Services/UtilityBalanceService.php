<?php

namespace App\Services;

use App\Models\Household;
use App\Models\User;
use App\Models\Utility;
use App\Support\UtilitySplit;
use Illuminate\Support\Collection;

class UtilityBalanceService
{
    public static function isLegacySettlementBill(Utility $utility, ?Household $household = null, ?EncryptedRecordService $crypto = null): bool
    {
        $type = $utility->type;
        if ($household && $crypto) {
            $type = (string) ($crypto->utilityResolved($utility, $household)['type'] ?? $type);
        }

        return stripos($type, 'kiegyenlít') !== false;
    }

    private function absoluteLedger(Collection $bills, bool $splitEnabled, Household $household, EncryptedRecordService $crypto): array
    {
        $householdReceivable = 0.0;
        $householdPayable = 0.0;
        $householdPaidTotal = 0.0;
        $partnerPaidTotal = 0.0;

        foreach ($bills as $bill) {
            if (self::isLegacySettlementBill($bill, $household, $crypto)) {
                continue;
            }

            if (! $splitEnabled) {
                continue;
            }

            $s = $crypto->utilityResolved($bill, $household);
            $total = (float) ($s['total'] ?? 0);
            // Resolved values are already generic; normalize again so
            // legacy stored values can never slip through.
            $paidBy = UtilitySplit::normalizePaidBy(
                isset($s['paid_by']) ? (string) $s['paid_by'] : null,
            );
            $splitRule = UtilitySplit::normalizeSplitRule(
                isset($s['split_rule']) ? (string) $s['split_rule'] : null,
            );

            if ($paidBy === null) {
                continue;
            }

            $householdPaid = $paidBy === UtilitySplit::PAID_BY_HOUSEHOLD;
            $partnerPaid = $paidBy === UtilitySplit::PAID_BY_PARTNER;

            if ($householdPaid) {
                $householdPaidTotal += $total;
            }
            if ($partnerPaid) {
                $partnerPaidTotal += $total;
            }

            if ($splitRule === UtilitySplit::RULE_SHARED) {
                // Per-bill ratio snapshot (legacy bills: 50%). The
                // partner owes their share of a household-paid bill;
                // the household owes its remainder share of a
                // partner-paid bill. Shares sum to the total.
                $partnerSharePercent = $s['partnerSharePercent'] ?? null;
                if ($householdPaid) {
                    $householdReceivable += UtilitySplit::partnerShare($total, $partnerSharePercent);
                }
                if ($partnerPaid) {
                    $householdPayable += UtilitySplit::householdShare($total, $partnerSharePercent);
                }
            } elseif ($splitRule === UtilitySplit::RULE_HOUSEHOLD_PRIVATE) {
                if ($partnerPaid) {
                    $householdPayable += $total;
                }
            } elseif ($splitRule === UtilitySplit::RULE_PARTNER_PRIVATE) {
                if ($householdPaid) {
                    $householdReceivable += $total;
                }
            }
        }

        return [
            'household_receivable' => round($householdReceivable, 2),
            'household_payable' => round($householdPayable, 2),
            'household_paid_total' => round($householdPaidTotal, 2),
            'partner_paid_total' => round($partnerPaidTotal, 2),
        ];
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
        $ledger = $this->absoluteLedger($bills, true, $household, $crypto);

        return [
            'partner_owes' => $ledger['household_receivable'],
            'household_owes' => $ledger['household_payable'],
            'net_amount' => round($ledger['household_receivable'] - $ledger['household_payable'], 2),
        ];
    }

    public function compute(Collection $bills, User $viewer, bool $splitEnabled, Household $household, EncryptedRecordService $crypto): array
    {
        $ledger = $this->absoluteLedger($bills, $splitEnabled, $household, $crypto);

        $onHouseholdSide = $household->utility_split_partner_id === null
            || (int) $viewer->id !== (int) $household->utility_split_partner_id;

        if ($onHouseholdSide) {
            $partnerOwesUs = $ledger['household_receivable'];
            $weOwePartner = $ledger['household_payable'];
            $wePaidTotal = $ledger['household_paid_total'];
            $partnerPaidTotal = $ledger['partner_paid_total'];
        } else {
            $partnerOwesUs = $ledger['household_payable'];
            $weOwePartner = $ledger['household_receivable'];
            $wePaidTotal = $ledger['partner_paid_total'];
            $partnerPaidTotal = $ledger['household_paid_total'];
        }

        $netBalance = round($partnerOwesUs - $weOwePartner, 2);

        return [
            'partner_owes_us' => round($partnerOwesUs, 2),
            'we_owe_partner' => round($weOwePartner, 2),
            'we_paid_total' => round($wePaidTotal, 2),
            'partner_paid_total' => round($partnerPaidTotal, 2),
            'net_balance' => $netBalance,
        ];
    }
}
