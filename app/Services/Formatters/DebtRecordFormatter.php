<?php

namespace App\Services\Formatters;

use App\Models\Debt;
use App\Models\Household;
use App\Support\DebtPayments;

class DebtRecordFormatter extends AbstractEncryptedRecordFormatter
{
    public function debtLegacy(Debt $d): array
    {
        return [
            'name' => (string) $d->name,
            'target_amount' => (float) $d->target_amount,
            'paid_amount' => (float) $d->paid_amount,
            'annual_interest_rate' => $d->annual_interest_rate !== null ? (float) $d->annual_interest_rate : null,
            'minimum_payment' => $d->minimum_payment !== null ? (float) $d->minimum_payment : null,
            'due_day' => $d->due_day !== null ? (int) $d->due_day : null,
            'status' => (string) $d->status,
        ];
    }

    public function debtResolved(Debt $d, Household $household): array
    {
        return $this->resolve($household, $d->encrypted_payload, $this->debtLegacy($d));
    }

    public function persistDebt(Debt $d, Household $household, array $sensitive): void
    {
        $this->persist($household, $d, $sensitive, [
            'name' => '—',
            'target_amount' => 0,
            'paid_amount' => 0,
            'annual_interest_rate' => null,
            'minimum_payment' => null,
            'due_day' => null,
            'status' => 'Még fizetendő',
        ]);
    }

    public function formatDebt(Debt $d, Household $household): array
    {
        $s = $this->debtResolved($d, $household);

        return [
            'id' => $d->id,
            'walletId' => $d->wallet_id,
            'wallet_id' => $d->wallet_id,
            'name' => (string) ($s['name'] ?? ''),
            'targetAmount' => (float) ($s['target_amount'] ?? 0),
            'paidAmount' => (float) ($s['paid_amount'] ?? 0),
            'annualInterestRate' => isset($s['annual_interest_rate']) ? (float) $s['annual_interest_rate'] : null,
            'minimumPayment' => isset($s['minimum_payment']) ? (float) $s['minimum_payment'] : null,
            'dueDay' => isset($s['due_day']) ? (int) $s['due_day'] : null,
            'status' => (string) ($s['status'] ?? ''),
            'budgetSyncEnabled' => (bool) ($s['budget_sync_enabled'] ?? false),
            'budgetStartYear' => isset($s['budget_start_year']) ? (int) $s['budget_start_year'] : null,
            'budgetStartMonth' => isset($s['budget_start_month']) ? (int) $s['budget_start_month'] : null,
            'paidInstallmentMonths' => $this->formatPaidInstallmentMonths($s),
            'installmentPayments' => $this->formatInstallmentPayments($d, $s),
            'dismissedDuplicateWarnings' => $this->formatDismissedDuplicateWarnings($s),
            'attachmentCount' => (int) ($d->attachments_count ?? $d->attachments()->count()),
        ];
    }

    /**
     * Stored months, de-duplicated and sorted. Mutations re-derive this
     * list from the payment rows (see DebtService); the stored value is
     * kept as-is on read so legacy months without payment rows survive.
     */
    private function formatPaidInstallmentMonths(array $s): array
    {
        $months = $s['paid_installment_months'] ?? [];
        if (! is_array($months)) {
            return [];
        }

        $months = array_values(array_unique(array_filter(
            $months,
            fn ($month) => DebtPayments::isValidPeriod($month),
        )));
        sort($months);

        return $months;
    }

    /** Warning keys the user confirmed are not duplicates; data stays untouched. */
    private function formatDismissedDuplicateWarnings(array $s): array
    {
        $keys = $s['dismissed_duplicate_warnings'] ?? [];
        if (! is_array($keys)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            $keys,
            fn ($key) => is_string($key) && $key !== '' && strlen($key) <= 255,
        )));
    }

    private function formatInstallmentPayments(Debt $d, array $s): array
    {
        $raw = $s['installment_payments'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        // Normalising on read gives legacy rows a stable id, a kind and a
        // principal/interest/fee split without rewriting stored data.
        $rows = DebtPayments::normalizeRows($raw, $d->id);

        // Newest first; within a period the later payment date first.
        usort($rows, function ($a, $b) {
            $byPeriod = strcmp((string) $b['period'], (string) $a['period']);
            if ($byPeriod !== 0) {
                return $byPeriod;
            }

            return strcmp((string) ($b['paid_at'] ?? ''), (string) ($a['paid_at'] ?? ''));
        });

        return array_map(fn (array $row) => DebtPayments::formatRow($row), $rows);
    }
}
